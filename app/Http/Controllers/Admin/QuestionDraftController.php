<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BankQuestion;
use App\Models\QuestionDraft;
use App\Services\AiQuestionGenerator;
use App\Services\QuestionBankWriter;
use App\Services\QuestionDocumentReader;
use App\Services\QuestionTextParser;
use App\Support\QuestionKey;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

/**
 * Impor soal dari PDF/Word dan draf soal AI. Semua hasil masuk tabel question_drafts,
 * ditinjau dan diedit admin, lalu hanya soal yang disetujui yang disimpan ke bank soal.
 */
class QuestionDraftController extends Controller
{
    public const IMPORT_MIMES = 'pdf,doc,docx';

    public const IMPORT_MAX_KB = 10240;

    public function import(Request $request, QuestionDocumentReader $reader, QuestionTextParser $parser): RedirectResponse
    {
        $validated = $request->validate([
            'import_material' => ['required', 'string', Rule::in($this->materialKeys())],
            'document' => ['required', 'file', 'mimes:'.self::IMPORT_MIMES, 'max:'.self::IMPORT_MAX_KB],
        ], [
            'import_material.required' => 'Pilih materi untuk soal yang diimpor.',
            'import_material.in' => 'Pilih materi dari daftar yang tersedia.',
            'document.required' => 'Pilih file PDF atau Word.',
            'document.mimes' => 'File impor harus berupa PDF (.pdf) atau Word (.doc/.docx).',
            'document.max' => 'Ukuran file impor maksimal 10 MB.',
            'document.uploaded' => 'File gagal diunggah. Pastikan ukurannya tidak lebih dari 10 MB.',
        ]);

        try {
            $text = $reader->extract($request->file('document'));
        } catch (RuntimeException $exception) {
            return back()->withInput()->withErrors(['document' => $exception->getMessage()]);
        }

        $parsed = $parser->parse($text);
        if ($parsed === []) {
            return back()->withInput()->withErrors(['document' => 'Tidak ada soal yang dikenali. Pastikan setiap soal diawali nomor (mis. "1.") dan pilihan diawali huruf (mis. "a." atau "A."). Lihat contoh format di bawah formulir.']);
        }

        $label = mb_substr(basename($request->file('document')->getClientOriginalName()), 0, 200);
        $batch = $this->storeBatch('import', $label, $validated['import_material'], $parsed, $request->user()->id);
        $flagged = collect($parsed)->filter(fn ($draft) => $draft['issues'] !== [])->count();

        return redirect()->route('admin.question-drafts.show', $batch)->with('status', count($parsed).' soal terbaca dari "'.$label.'"'.($flagged > 0 ? ', '.$flagged.' perlu diperiksa' : '').'. Belum ada yang disimpan ke bank soal: periksa, edit, lalu setujui soal yang benar.');
    }

    public function generate(Request $request, AiQuestionGenerator $ai): RedirectResponse
    {
        $validated = $request->validate([
            'ai_material' => ['required', 'string', Rule::in($this->materialKeys())],
            'ai_source' => ['nullable', 'string', 'max:20000'],
            'ai_count' => ['required', 'integer', 'min:1', 'max:'.AiQuestionGenerator::MAX_QUESTIONS],
            'ai_types' => ['required', 'array', 'min:1'],
            'ai_types.*' => [Rule::in(array_keys(QuestionKey::TYPES))],
            'ai_difficulty' => ['required', Rule::in(array_keys(AiQuestionGenerator::DIFFICULTIES))],
        ], [
            'ai_material.required' => 'Pilih materi untuk draf soal AI.',
            'ai_count.max' => 'Jumlah soal AI maksimal '.AiQuestionGenerator::MAX_QUESTIONS.' per permintaan.',
            'ai_types.required' => 'Pilih minimal satu tipe soal.',
            'ai_source.max' => 'Teks sumber maksimal 20.000 karakter. Ringkas atau bagi menjadi beberapa permintaan.',
        ]);

        $types = array_values(array_unique($validated['ai_types']));
        $topic = $this->materialLabel($validated['ai_material']);

        try {
            $drafts = $ai->generate($topic, $validated['ai_source'] ?? null, (int) $validated['ai_count'], $types, $validated['ai_difficulty']);
        } catch (RuntimeException $exception) {
            return back()->withInput()->withErrors(['ai' => $exception->getMessage()]);
        }

        $batch = $this->storeBatch('ai', 'AI · '.$topic, $validated['ai_material'], $drafts, $request->user()->id, [
            'types' => $types,
            'difficulty' => $validated['ai_difficulty'],
            'source' => $validated['ai_source'] ?? null,
        ]);

        return redirect()->route('admin.question-drafts.show', $batch)->with('status', count($drafts).' draf soal dibuat oleh AI. Tinjau setiap soal; tidak ada yang tampil ke siswa sebelum disetujui dan dimasukkan ke kuis.');
    }

    public function show(string $batch): View
    {
        $drafts = QuestionDraft::query()->where('batch', $batch)->orderBy('id')->get();
        abort_if($drafts->isEmpty(), 404);

        return view('admin.quizzes.drafts', [
            'batch' => $batch,
            'source' => $drafts->first()->source,
            'label' => $drafts->first()->batch_label,
            'drafts' => $drafts->map(fn (QuestionDraft $draft) => ['model' => $draft, ...$this->summary($draft)]),
            'materialLabels' => BankQuestion::materialOptions()->flatMap(fn (array $options) => $options)->all(),
        ]);
    }

    public function edit(QuestionDraft $questionDraft): View
    {
        abort_unless($questionDraft->status === 'pending', 404);

        return view('admin.quizzes.draft-form', [
            'draft' => $questionDraft,
            'values' => $questionDraft->payload,
            'materialOptions' => BankQuestion::materialOptions(),
        ]);
    }

    public function update(Request $request, QuestionDraft $questionDraft): RedirectResponse
    {
        abort_unless($questionDraft->status === 'pending', 404);

        $input = $request->only(['material', 'category', 'points', 'prompt', 'explanation', 'type', 'choices', 'correct_answer', 'tf_answer', 'pairs']);
        QuestionBankWriter::attributes($input);
        $questionDraft->update([
            'payload' => [...$questionDraft->payload, ...$input],
            'issues' => [],
        ]);

        return redirect()->route('admin.question-drafts.show', $questionDraft->batch)->with('status', 'Draf soal diperbarui dan ditandai sudah diperiksa.');
    }

    /**
     * Simpan draf terpilih yang valid ke bank soal (status tersedia).
     */
    public function approve(Request $request, string $batch): RedirectResponse
    {
        $ids = $this->selectedIds($request, $batch);
        $drafts = QuestionDraft::query()->where('batch', $batch)->where('status', 'pending')->whereIn('id', $ids)->orderBy('id')->get();
        $saved = 0;
        $failed = [];

        DB::transaction(function () use ($drafts, $request, &$saved, &$failed): void {
            foreach ($drafts as $index => $draft) {
                try {
                    $attributes = QuestionBankWriter::attributes([...$draft->payload, 'status' => 'available']);
                } catch (ValidationException $exception) {
                    $failed[] = 'Soal '.($index + 1).': '.collect($exception->errors())->flatten()->first();

                    continue;
                }

                $question = BankQuestion::query()->create([...$attributes, 'source' => $draft->source, 'created_by' => $request->user()->id]);
                $draft->update(['status' => 'approved', 'bank_question_id' => $question->id]);
                $saved++;
            }
        });

        $redirect = redirect()->route('admin.question-drafts.show', $batch)->with('status', $saved.' soal disimpan ke bank soal.');

        return $failed === [] ? $redirect : $redirect->withErrors(['drafts' => 'Belum disimpan karena belum lengkap: '.implode(' · ', $failed)]);
    }

    public function reject(Request $request, string $batch): RedirectResponse
    {
        $count = QuestionDraft::query()->where('batch', $batch)->where('status', 'pending')->whereIn('id', $this->selectedIds($request, $batch))->update(['status' => 'rejected']);

        return redirect()->route('admin.question-drafts.show', $batch)->with('status', $count.' draf ditolak dan tidak akan disimpan.');
    }

    /**
     * Buat ulang satu draf AI dengan tipe dan kategori yang sama.
     */
    public function regenerate(Request $request, QuestionDraft $questionDraft, AiQuestionGenerator $ai): RedirectResponse
    {
        abort_unless($questionDraft->status === 'pending' && $questionDraft->source === 'ai', 404);

        $payload = $questionDraft->payload;
        $type = $payload['type'] ?? 'mc';
        $meta = $payload['_meta'] ?? [];

        try {
            [$fresh] = $ai->generate(
                $this->materialLabel((string) ($payload['material'] ?? '')),
                $meta['source'] ?? null,
                1,
                [$type],
                in_array($payload['category'] ?? null, ['LOTS', 'HOTS'], true) ? $payload['category'] : 'mixed',
                (string) ($payload['prompt'] ?? ''),
            );
        } catch (RuntimeException $exception) {
            return back()->withErrors(['ai' => $exception->getMessage()]);
        }

        $questionDraft->update([
            'payload' => [...$fresh['input'], 'material' => $payload['material'] ?? null, '_meta' => $meta],
            'issues' => $fresh['issues'],
        ]);

        return redirect()->route('admin.question-drafts.show', $questionDraft->batch)->with('status', 'Draf soal dibuat ulang oleh AI.');
    }

    /**
     * Ringkasan draf untuk halaman tinjauan: valid/tidak, kunci, dan kesalahan validasi.
     *
     * @return array{valid: bool, errors: list<string>, key: string}
     */
    private function summary(QuestionDraft $draft): array
    {
        try {
            $attributes = QuestionBankWriter::attributes($draft->payload);

            return ['valid' => true, 'errors' => [], 'key' => QuestionKey::describeKey($attributes['type'], $attributes['choices'], $attributes['correct_answer'], $attributes['answer_key'])];
        } catch (ValidationException $exception) {
            return ['valid' => false, 'errors' => collect($exception->errors())->flatten()->unique()->values()->all(), 'key' => '—'];
        }
    }

    /**
     * @param  list<array{input: array<string, mixed>, issues: list<string>}>  $drafts
     * @param  array<string, mixed>  $meta
     */
    private function storeBatch(string $source, string $label, string $material, array $drafts, int $userId, array $meta = []): string
    {
        $batch = (string) Str::uuid();

        DB::transaction(function () use ($drafts, $batch, $source, $label, $material, $userId, $meta): void {
            foreach ($drafts as $draft) {
                QuestionDraft::query()->create([
                    'batch' => $batch,
                    'source' => $source,
                    'batch_label' => $label,
                    'payload' => [...$draft['input'], 'material' => $material, '_meta' => $meta],
                    'issues' => $draft['issues'],
                    'status' => 'pending',
                    'created_by' => $userId,
                ]);
            }
        });

        return $batch;
    }

    /**
     * @return list<int>
     */
    private function selectedIds(Request $request, string $batch): array
    {
        $request->validate(['draft_ids' => ['required', 'array', 'min:1'], 'draft_ids.*' => ['integer']], [
            'draft_ids.required' => 'Pilih minimal satu draf soal.',
        ]);

        return array_map('intval', $request->input('draft_ids'));
    }

    /**
     * @return list<string>
     */
    private function materialKeys(): array
    {
        return BankQuestion::materialOptions()->flatMap(fn (array $options) => array_keys($options))->all();
    }

    private function materialLabel(string $key): string
    {
        $label = BankQuestion::materialOptions()->flatMap(fn (array $options) => $options)->get($key, 'Informatika');

        return trim((string) preg_replace('/^\d+\s*·\s*/u', '', (string) $label));
    }
}
