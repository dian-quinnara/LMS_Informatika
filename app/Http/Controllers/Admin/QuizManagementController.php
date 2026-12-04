<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BankQuestion;
use App\Models\QuestionDraft;
use App\Models\Simulation;
use App\Models\Subject;
use App\Services\AiQuestionGenerator;
use App\Services\QuestionBankWriter;
use App\Support\QuestionKey;
use App\Support\StoredAttachment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Menu 6 · Kelola Soal & Kuis: bank soal (pilihan ganda, benar/salah, menjodohkan),
 * kunci & pembahasan, penyusun kuis dengan pratinjau, serta waktu dan batas percobaan.
 * Impor dokumen dan draf AI ada di QuestionDraftController.
 */
class QuizManagementController extends Controller
{
    public function index(Request $request, AiQuestionGenerator $ai): View
    {
        $materialOptions = BankQuestion::materialOptions();
        $filters = $this->filters($request, $materialOptions->flatMap(fn (array $options) => array_keys($options))->all());

        $questions = $this->filteredQuestions($filters)
            ->with('material:id,title,subject_id')
            ->withCount('quizQuestions')
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return view('admin.quizzes.index', [
            'materialOptions' => $materialOptions,
            'questions' => $questions,
            'filters' => $filters,
            'categoryCounts' => BankQuestion::query()->selectRaw('category, count(*) as total')->groupBy('category')->pluck('total', 'category'),
            'typeCounts' => BankQuestion::query()->selectRaw('type, count(*) as total')->groupBy('type')->pluck('total', 'type'),
            'quizzes' => Simulation::query()->with('subject:id,name')->withCount(['questions', 'attempts'])->withSum('questions', 'points')->latest()->get(),
            'draftBatches' => QuestionDraft::query()
                ->where('status', 'pending')
                ->selectRaw('batch, source, max(batch_label) as batch_label, count(*) as total, max(created_at) as created_at')
                ->groupBy('batch', 'source')
                ->orderByDesc('created_at')
                ->get(),
            'aiConfigured' => $ai->isConfigured(),
            'aiModel' => $ai->model(),
        ]);
    }

    public function storeQuestion(Request $request): RedirectResponse
    {
        $question = new BankQuestion([...QuestionBankWriter::attributes($request->all()), 'source' => 'manual', 'created_by' => $request->user()->id]);
        $this->validateAttachment($request);
        $this->applyAttachment($question, $request);
        $question->save();

        return redirect()->route('admin.quizzes.index')->with('status', 'Soal '.QuestionKey::label($question->type).' disimpan ke bank soal'.($question->status === 'draft' ? ' sebagai draf.' : '.'));
    }

    public function showQuestion(BankQuestion $bankQuestion): View
    {
        return view('admin.quizzes.question-preview', [
            'question' => $bankQuestion->loadCount('quizQuestions'),
            'options' => QuestionKey::studentOptions($bankQuestion->type, $bankQuestion->choices, $bankQuestion->id),
        ]);
    }

    public function editQuestion(BankQuestion $bankQuestion): View
    {
        return view('admin.quizzes.question-form', [
            'question' => $bankQuestion->loadCount('quizQuestions'),
            'values' => $bankQuestion->formInput(),
            'materialOptions' => BankQuestion::materialOptions(),
        ]);
    }

    public function updateQuestion(Request $request, BankQuestion $bankQuestion): RedirectResponse
    {
        $attributes = QuestionBankWriter::attributes($request->all());
        $this->validateAttachment($request);
        $oldPath = $bankQuestion->attachment_path;
        $bankQuestion->fill($attributes);
        $this->applyAttachment($bankQuestion, $request);
        $bankQuestion->save();

        if ($oldPath !== $bankQuestion->attachment_path) {
            BankQuestion::deleteAttachmentIfUnused($oldPath);
        }

        return redirect()->route('admin.quizzes.index')->with('status', 'Soal di bank soal diperbarui. Kuis yang sudah dibuat tetap memakai salinan soal lama.');
    }

    public function duplicateQuestion(Request $request, BankQuestion $bankQuestion): RedirectResponse
    {
        $copy = $bankQuestion->replicate(['quiz_questions_count']);
        $copy->fill(['status' => 'draft', 'source' => 'manual', 'created_by' => $request->user()->id, 'prompt' => mb_substr('(Salinan) '.$bankQuestion->prompt, 0, 2000)]);
        $copy->save();

        return redirect()->route('admin.question-bank.edit', $copy)->with('status', 'Salinan soal dibuat sebagai draf. Ubah seperlunya lalu simpan.');
    }

    public function destroyQuestion(BankQuestion $bankQuestion): RedirectResponse
    {
        $usage = $bankQuestion->quizQuestions()->count();
        if ($usage > 0) {
            return back()->withErrors(['question' => 'Soal ini dipakai di '.$usage.' kuis sehingga tidak dapat dihapus. Ubah statusnya menjadi Draf agar tidak dipakai di kuis baru.']);
        }

        $path = $bankQuestion->attachment_path;
        $bankQuestion->delete();
        BankQuestion::deleteAttachmentIfUnused($path);

        return redirect()->route('admin.quizzes.index')->with('status', 'Soal dihapus dari bank soal.');
    }

    public function questionAttachment(BankQuestion $bankQuestion): StreamedResponse
    {
        return StoredAttachment::stream($bankQuestion->attachment_path, $bankQuestion->attachment_name, $bankQuestion->attachment_mime);
    }

    /**
     * Penyusun kuis: pilih soal tersedia (kunci lengkap) dari bank soal.
     */
    public function createQuiz(Request $request): View
    {
        $materialOptions = BankQuestion::materialOptions();
        $filters = $this->filters($request, $materialOptions->flatMap(fn (array $options) => array_keys($options))->all());
        $filters['status'] = 'available';
        $filters['q'] = null;

        $questions = $this->filteredQuestions($filters)->with('material:id,title')->orderBy('topic')->orderBy('material_id')->latest()->get()
            ->filter(fn (BankQuestion $question) => $question->keyIssues() === []);

        return view('admin.quizzes.create', [
            'materialOptions' => $materialOptions,
            'filters' => $filters,
            'questions' => $questions,
            'subjects' => Subject::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Buat kuis dengan menyalin soal terpilih dari bank soal, lalu buka pratinjaunya.
     */
    public function storeQuiz(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'subject_id' => ['required', 'integer', 'exists:subjects,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:240'],
            'max_attempts' => ['nullable', 'integer', 'min:1', 'max:20'],
            'question_ids' => ['required', 'array', 'min:1', 'max:100'],
            'question_ids.*' => ['integer', 'distinct', 'exists:bank_questions,id'],
        ], [
            'subject_id.required' => 'Pilih topik kuis.',
            'question_ids.required' => 'Pilih minimal satu soal dari bank soal.',
        ]);

        $bank = BankQuestion::query()->whereIn('id', $validated['question_ids'])->get()->keyBy('id');
        $unusable = $bank->reject(fn (BankQuestion $question) => $question->isUsable());
        if ($unusable->isNotEmpty()) {
            throw ValidationException::withMessages(['question_ids' => 'Soal berikut masih draf atau kunci jawabannya belum lengkap: '.$unusable->pluck('id')->map(fn ($id) => '#'.$id)->implode(', ').'.']);
        }

        $published = $request->boolean('is_published');
        $quiz = DB::transaction(function () use ($validated, $published, $bank): Simulation {
            $quiz = Simulation::query()->create([
                'subject_id' => $validated['subject_id'],
                'title' => $validated['title'],
                'description' => $validated['description'] ?? null,
                'duration_minutes' => $validated['duration_minutes'],
                'max_attempts' => $validated['max_attempts'] ?? null,
                'is_published' => $published,
                'published_at' => $published ? now() : null,
            ]);

            foreach (array_values($validated['question_ids']) as $position => $id) {
                $source = $bank[$id];
                $quiz->questions()->create([
                    'bank_question_id' => $source->id,
                    'category' => $source->category,
                    'type' => $source->type,
                    'prompt' => $source->prompt,
                    'choices' => $source->choices,
                    'correct_answer' => $source->correct_answer,
                    'answer_key' => $source->answer_key,
                    'explanation' => $source->explanation,
                    'points' => $source->points,
                    'position' => $position + 1,
                    // Soal kuis memakai file lampiran yang sama; file dihapus hanya bila tidak dipakai lagi.
                    'attachment_path' => $source->attachment_path,
                    'attachment_name' => $source->attachment_name,
                    'attachment_mime' => $source->attachment_mime,
                ]);
            }

            return $quiz;
        });

        return redirect()->route('admin.quizzes.preview', $quiz)->with('status', 'Kuis "'.$quiz->title.'" dibuat dengan '.count($validated['question_ids']).' soal'.($published ? ' dan diterbitkan.' : ' sebagai draf. Periksa pratinjau sebelum menerbitkan.'));
    }

    /**
     * Pratinjau kuis seperti yang dilihat siswa, beserta kunci jawaban untuk admin.
     */
    public function previewQuiz(Simulation $simulation): View
    {
        $simulation->load(['subject:id,name', 'questions' => fn ($query) => $query->orderBy('position')])->loadCount('attempts');

        return view('admin.quizzes.preview', [
            'quiz' => $simulation,
            'totalPoints' => $simulation->questions->sum('points'),
        ]);
    }

    /**
     * Atur waktu, batas percobaan, dan status publikasi kuis.
     */
    public function updateQuiz(Request $request, Simulation $simulation): RedirectResponse
    {
        $validated = $request->validate([
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:240'],
            'max_attempts' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);
        $published = $request->boolean('is_published');

        if ($published && ! $simulation->questions()->exists()) {
            return back()->withErrors(['is_published' => 'Kuis tanpa soal tidak dapat diterbitkan.']);
        }

        $simulation->update([
            'duration_minutes' => $validated['duration_minutes'],
            'max_attempts' => $validated['max_attempts'] ?? null,
            'is_published' => $published,
            'published_at' => $published ? ($simulation->published_at ?? now()) : null,
        ]);

        return back()->with('status', 'Pengaturan kuis "'.$simulation->title.'" disimpan'.($published ? ' dan kuis tampil untuk siswa.' : ' sebagai draf.'));
    }

    /**
     * @param  list<string>  $materialKeys
     * @return array{q: ?string, material: ?string, type: ?string, category: ?string, status: ?string}
     */
    private function filters(Request $request, array $materialKeys): array
    {
        $q = trim((string) $request->query('q', ''));

        return [
            'q' => $q === '' ? null : mb_substr($q, 0, 100),
            'material' => in_array($request->query('material'), $materialKeys, true) ? $request->query('material') : null,
            'type' => array_key_exists((string) $request->query('type'), QuestionKey::TYPES) ? $request->query('type') : null,
            'category' => in_array($request->query('category'), BankQuestion::CATEGORIES, true) ? $request->query('category') : null,
            'status' => array_key_exists((string) $request->query('status'), BankQuestion::STATUSES) ? $request->query('status') : null,
        ];
    }

    /**
     * @param  array<string, ?string>  $filters
     * @return Builder<BankQuestion>
     */
    private function filteredQuestions(array $filters): Builder
    {
        return BankQuestion::query()
            ->when($filters['q'], fn (Builder $query, string $search) => $query->where('prompt', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->when($filters['material'], function (Builder $query, string $key): void {
                [$type, $value] = explode(':', $key, 2);
                $type === 'topic' ? $query->where('topic', $value) : $query->where('material_id', (int) $value);
            })
            ->when($filters['type'], fn (Builder $query, string $type) => $query->where('type', $type))
            ->when($filters['category'], fn (Builder $query, string $category) => $query->where('category', $category))
            ->when($filters['status'], fn (Builder $query, string $status) => $query->where('status', $status));
    }

    private function validateAttachment(Request $request): void
    {
        $request->validate([
            'attachment' => ['nullable', 'file', 'mimes:'.BankQuestion::ATTACHMENT_MIMES, 'max:'.BankQuestion::ATTACHMENT_MAX_KB],
        ], [
            'attachment.mimes' => 'File soal harus berupa PDF, Word (doc/docx), atau gambar (jpg, png, gif, webp).',
            'attachment.max' => 'Ukuran file soal maksimal 10 MB.',
        ]);
    }

    /**
     * Ganti atau hapus lampiran soal. File lama dihapus oleh pemanggil bila tidak dipakai kuis.
     */
    private function applyAttachment(BankQuestion $question, Request $request): void
    {
        if ($request->hasFile('attachment')) {
            $question->fill(StoredAttachment::store($request->file('attachment'), 'question-bank'));
        } elseif ($request->boolean('remove_attachment')) {
            $question->fill(['attachment_path' => null, 'attachment_name' => null, 'attachment_mime' => null]);
        }
    }
}
