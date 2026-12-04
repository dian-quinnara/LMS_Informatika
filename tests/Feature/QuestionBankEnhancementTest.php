<?php

namespace Tests\Feature;

use App\Models\Attempt;
use App\Models\BankQuestion;
use App\Models\QuestionDraft;
use App\Models\Simulation;
use App\Models\Subject;
use App\Models\User;
use App\Services\AiQuestionGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

class QuestionBankEnhancementTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin']);
    }

    private function student(): User
    {
        return User::factory()->create(['role' => 'student', 'class_name' => 'XE1', 'nis' => (string) fake()->unique()->numberBetween(10000, 99999)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function base(array $extra = []): array
    {
        return ['material' => 'topic:searching', 'category' => 'LOTS', 'points' => 2, 'prompt' => 'Pertanyaan uji', 'explanation' => 'Pembahasan uji', ...$extra];
    }

    /**
     * @return array<string, mixed>
     */
    private function mc(array $extra = []): array
    {
        return $this->base(['type' => 'mc', 'choices' => ['A' => 'Satu', 'B' => 'Dua', 'C' => 'Tiga', 'D' => 'Empat', 'E' => 'Lima'], 'correct_answer' => 'E', ...$extra]);
    }

    /**
     * @return array<string, mixed>
     */
    private function matching(array $extra = []): array
    {
        return $this->base(['type' => 'matching', 'prompt' => 'Jodohkan istilah berikut', 'pairs' => [
            ['left' => 'Sequential Search', 'right' => 'Memeriksa satu per satu'],
            ['left' => 'Binary Search', 'right' => 'Membagi data terurut menjadi dua'],
            ['left' => 'Bubble Sort', 'right' => 'Menukar elemen bersebelahan'],
        ], ...$extra]);
    }

    private function pdf(array $lines): string
    {
        $stream = "BT /F1 11 Tf 50 780 Td 14 TL\n";
        foreach ($lines as $line) {
            $stream .= '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line).") Tj T*\n";
        }
        $stream .= 'ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";
    }

    /**
     * Arsip ZIP tanpa kompresi (cukup untuk .docx uji).
     *
     * @param  array<string, string>  $files
     */
    private function zip(array $files): string
    {
        $data = '';
        $central = '';
        foreach ($files as $name => $content) {
            $crc = crc32($content);
            $offset = strlen($data);
            $data .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0, 0, 0, 0, $crc, strlen($content), strlen($content), strlen($name), 0).$name.$content;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0, 0, 0, 0, $crc, strlen($content), strlen($content), strlen($name), 0, 0, 0, 0, 0, $offset).$name;
        }

        return $data.$central.pack('VvvvvVVv', 0x06054B50, 0, 0, count($files), count($files), strlen($central), strlen($data), 0);
    }

    /**
     * @param  list<array{0: string, 1?: string}>  $paragraphs  [teks, numId opsional]
     */
    private function docx(array $paragraphs): string
    {
        $w = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $body = '';
        foreach ($paragraphs as $paragraph) {
            $numbering = isset($paragraph[1]) ? '<w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="'.$paragraph[1].'"/></w:numPr></w:pPr>' : '';
            $body .= '<w:p>'.$numbering.'<w:r><w:t xml:space="preserve">'.htmlspecialchars($paragraph[0], ENT_XML1).'</w:t></w:r></w:p>';
        }

        return $this->zip([
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="'.$w.'"><w:body>'.$body.'</w:body></w:document>',
            'word/numbering.xml' => '<?xml version="1.0"?><w:numbering xmlns:w="'.$w.'">'
                .'<w:abstractNum w:abstractNumId="0"><w:lvl w:ilvl="0"><w:numFmt w:val="decimal"/></w:lvl></w:abstractNum>'
                .'<w:abstractNum w:abstractNumId="1"><w:lvl w:ilvl="0"><w:numFmt w:val="lowerLetter"/></w:lvl></w:abstractNum>'
                .'<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num><w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num></w:numbering>',
        ]);
    }

    private function fakeAi(array $response): void
    {
        config(['services.anthropic.key' => 'test-key-not-real']);
        $this->app->instance(AiQuestionGenerator::class, new class($response) extends AiQuestionGenerator
        {
            public int $calls = 0;

            public function __construct(private array $response) {}

            protected function requestJson(string $system, string $user): array
            {
                $this->calls++;

                return $this->response;
            }
        });
    }

    public function test_admin_creates_multiple_choice_with_five_options_and_validation(): void
    {
        $this->actingAs($this->admin());

        $this->post(route('admin.question-bank.store'), $this->mc())->assertSessionHasNoErrors();
        $question = BankQuestion::query()->firstOrFail();
        $this->assertSame(['mc', 'E', 'available', 'manual'], [$question->type, $question->correct_answer, $question->status, $question->source]);
        $this->assertCount(5, $question->choices);

        // Hanya dua pilihan diisi (A, B) tetap sah; sisa pilihan dibuang.
        $this->post(route('admin.question-bank.store'), $this->mc(['choices' => ['A' => 'Ya', 'B' => 'Tidak'], 'correct_answer' => 'B']))->assertSessionHasNoErrors();
        $this->assertSame(['A' => 'Ya', 'B' => 'Tidak'], BankQuestion::query()->latest('id')->first()->choices);

        $this->post(route('admin.question-bank.store'), $this->mc(['choices' => ['A' => 'Ya', 'C' => 'Lompat'], 'correct_answer' => 'A']))->assertSessionHasErrors('choices');
        $this->post(route('admin.question-bank.store'), $this->mc(['choices' => ['A' => 'Ya', 'B' => 'Tidak'], 'correct_answer' => 'D']))->assertSessionHasErrors('correct_answer');
        $this->post(route('admin.question-bank.store'), $this->mc(['choices' => ['A' => 'Satu saja'], 'correct_answer' => null]))->assertSessionHasErrors(['choices', 'correct_answer']);
        $this->assertSame(2, BankQuestion::query()->count());
    }

    public function test_admin_creates_true_false_question(): void
    {
        $this->actingAs($this->admin());

        $this->post(route('admin.question-bank.store'), $this->base(['type' => 'tf', 'prompt' => 'Binary search butuh data terurut.', 'tf_answer' => 'B']))->assertSessionHasNoErrors();
        $question = BankQuestion::query()->firstOrFail();
        $this->assertSame(['tf', 'B', ['B' => 'Benar', 'S' => 'Salah']], [$question->type, $question->correct_answer, $question->choices]);

        $this->post(route('admin.question-bank.store'), $this->base(['type' => 'tf', 'tf_answer' => null]))->assertSessionHasErrors('tf_answer');
        $this->post(route('admin.question-bank.store'), $this->base(['type' => 'tf', 'tf_answer' => 'X']))->assertSessionHasErrors('tf_answer');
    }

    public function test_admin_creates_matching_question_with_secure_answer_key(): void
    {
        $this->actingAs($this->admin());

        $this->post(route('admin.question-bank.store'), $this->matching())->assertSessionHasNoErrors();
        $question = BankQuestion::query()->firstOrFail();
        $this->assertSame('matching', $question->type);
        $this->assertSame(['L1', 'L2', 'L3'], array_keys($question->choices['left']));
        $this->assertSame('Membagi data terurut menjadi dua', $question->choices['right'][$question->answer_key['L2']]);
        foreach (array_keys($question->choices['right']) as $rightId) {
            $this->assertMatchesRegularExpression('/^r[a-z0-9]{6}$/', $rightId);
        }
        $this->assertSame([], $question->keyIssues());
        // Edit menampilkan kembali pasangan yang benar.
        $this->get(route('admin.question-bank.edit', $question))->assertOk()->assertSee('value="Membagi data terurut menjadi dua"', false)->assertSee('value="matching" selected', false);

        $this->post(route('admin.question-bank.store'), $this->matching(['pairs' => [['left' => 'Satu', 'right' => 'Pasangan']]]))->assertSessionHasErrors('pairs');
        $this->post(route('admin.question-bank.store'), $this->matching(['pairs' => [['left' => 'A', 'right' => 'Sama'], ['left' => 'B', 'right' => 'sama']]]))->assertSessionHasErrors('pairs.1.right');
        $this->post(route('admin.question-bank.store'), $this->matching(['pairs' => [['left' => 'A', 'right' => 'x'], ['left' => '', 'right' => 'y']]]))->assertSessionHasErrors('pairs.1.left');

    }

    public function test_incomplete_or_draft_questions_cannot_be_used_in_a_quiz(): void
    {
        $subject = Subject::factory()->create();
        $this->actingAs($this->admin());
        $this->post(route('admin.question-bank.store'), $this->mc(['status' => 'draft']))->assertSessionHasNoErrors();
        $draft = BankQuestion::query()->firstOrFail();
        $broken = BankQuestion::query()->create(['topic' => 'sorting', 'category' => 'LOTS', 'type' => 'mc', 'prompt' => 'Rusak', 'choices' => ['A' => 'x', 'B' => 'y'], 'correct_answer' => 'D', 'points' => 1, 'status' => 'available']);

        $this->assertNotSame([], $broken->keyIssues());
        $this->get(route('admin.quizzes.create'))->assertOk()->assertDontSee('Rusak')->assertDontSee('Pertanyaan uji');
        $this->get(route('admin.question-bank.show', $broken))->assertOk()->assertSee('Soal belum dapat dipakai di kuis');

        $this->post(route('admin.quizzes.store'), ['subject_id' => $subject->id, 'title' => 'Kuis', 'duration_minutes' => 10, 'question_ids' => [$draft->id, $broken->id]])
            ->assertSessionHasErrors('question_ids');
        $this->assertSame(0, Simulation::query()->count());
    }

    public function test_pdf_import_shows_preview_flags_missing_keys_and_saves_only_approved(): void
    {
        $this->actingAs($this->admin());
        $file = UploadedFile::fake()->createWithContent('soal-searching.pdf', $this->pdf([
            'ULANGAN INFORMATIKA',
            '1. Apa syarat utama binary search?',
            'a. Data terurut b. Data acak c. Data kosong d. Data ganda',
            'Kunci: A',
            'Pembahasan: Binary search membagi data terurut.',
            '2. Bubble sort membandingkan elemen yang bersebelahan. (B/S)',
            'Jawaban: Benar',
            '3. Algoritma yang memeriksa data satu per satu adalah',
            'a. Binary search',
            'b. Sequential search',
            '4. Jodohkan istilah berikut',
            'Sequential Search = Memeriksa satu per satu',
            'Binary Search = Membagi dua data terurut',
        ]));

        $response = $this->post(route('admin.question-import.store'), ['import_material' => 'topic:searching', 'document' => $file]);
        $batch = QuestionDraft::query()->value('batch');
        $response->assertRedirect(route('admin.question-drafts.show', $batch));
        $this->assertSame(0, BankQuestion::query()->count());

        $drafts = QuestionDraft::query()->orderBy('id')->get();
        $this->assertCount(4, $drafts);
        $this->assertSame(['mc', 'A', 'Binary search membagi data terurut.'], [$drafts[0]->payload['type'], $drafts[0]->payload['correct_answer'], $drafts[0]->payload['explanation']]);
        $this->assertSame(['tf', 'B'], [$drafts[1]->payload['type'], $drafts[1]->payload['tf_answer']]);
        $this->assertNull($drafts[2]->payload['correct_answer']);
        $this->assertContains('Kunci jawaban tidak ditemukan. Isi kunci secara manual.', $drafts[2]->issues);
        $this->assertSame('matching', $drafts[3]->payload['type']);

        $this->get(route('admin.question-drafts.show', $batch))
            ->assertOk()
            ->assertSee('Apa syarat utama binary search?')
            ->assertSee('BELUM LENGKAP')
            ->assertSee('Kunci jawaban tidak ditemukan');

        // Soal tanpa kunci tidak dapat disetujui; soal lain tersimpan.
        $this->post(route('admin.question-drafts.approve', $batch), ['draft_ids' => $drafts->pluck('id')->all()])->assertSessionHasErrors('drafts');
        $this->assertSame(3, BankQuestion::query()->count());
        $this->assertSame('pending', $drafts[2]->fresh()->status);
        $this->assertSame(['import'], BankQuestion::query()->distinct()->pluck('source')->all());

        // Admin melengkapi kunci lalu menyetujui.
        $this->get(route('admin.question-drafts.edit', $drafts[2]))->assertOk()->assertSee('Algoritma yang memeriksa data satu per satu adalah');
        $this->put(route('admin.question-drafts.update', $drafts[2]), [...$drafts[2]->payload, 'correct_answer' => 'B'])->assertSessionHasNoErrors();
        $this->post(route('admin.question-drafts.approve', $batch), ['draft_ids' => [$drafts[2]->id]])->assertSessionHasNoErrors();
        $this->assertSame('B', BankQuestion::query()->where('prompt', 'Algoritma yang memeriksa data satu per satu adalah')->value('correct_answer'));
    }

    public function test_word_import_reads_auto_numbering_and_rejects_selected_drafts(): void
    {
        $this->actingAs($this->admin());
        $file = UploadedFile::fake()->createWithContent('soal.docx', $this->docx([
            ['Ulangan Sorting'],
            ['Algoritma yang menukar elemen bersebelahan adalah', '1'],
            ['Bubble Sort', '2'],
            ['Selection Sort', '2'],
            ['Insertion Sort', '2'],
            ['Kunci: a'],
            ['Selection sort memilih nilai terkecil setiap putaran. (B/S)', '1'],
            ['Kunci: Benar'],
        ]));

        $this->post(route('admin.question-import.store'), ['import_material' => 'topic:sorting', 'document' => $file])->assertSessionHasNoErrors();
        $drafts = QuestionDraft::query()->orderBy('id')->get();
        $this->assertCount(2, $drafts);
        $this->assertSame(['A' => 'Bubble Sort', 'B' => 'Selection Sort', 'C' => 'Insertion Sort', 'D' => '', 'E' => ''], $drafts[0]->payload['choices']);
        $this->assertSame('A', $drafts[0]->payload['correct_answer']);
        $this->assertSame(['tf', 'B'], [$drafts[1]->payload['type'], $drafts[1]->payload['tf_answer']]);

        $this->post(route('admin.question-drafts.reject', $drafts[0]->batch), ['draft_ids' => [$drafts[1]->id]])->assertSessionHasNoErrors();
        $this->assertSame('rejected', $drafts[1]->fresh()->status);
        $this->post(route('admin.question-drafts.approve', $drafts[0]->batch), ['draft_ids' => [$drafts[1]->id]])->assertSessionHasNoErrors();
        $this->assertSame(0, BankQuestion::query()->count());
    }

    public function test_invalid_import_files_are_rejected_with_clear_messages(): void
    {
        $this->actingAs($this->admin());
        $post = fn (UploadedFile $file) => $this->post(route('admin.question-import.store'), ['import_material' => 'topic:searching', 'document' => $file]);

        $post(UploadedFile::fake()->create('soal.txt', 5, 'text/plain'))->assertSessionHasErrors(['document' => 'File impor harus berupa PDF (.pdf) atau Word (.doc/.docx).']);
        $post(UploadedFile::fake()->create('besar.pdf', 11000, 'application/pdf'))->assertSessionHasErrors(['document' => 'Ukuran file impor maksimal 10 MB.']);
        $post(UploadedFile::fake()->createWithContent('rusak.pdf', 'ini bukan pdf'))->assertSessionHasErrors('document');
        $this->assertStringContainsString('PDF tidak dapat dibaca', session('errors')->first('document'));
        $post(UploadedFile::fake()->createWithContent('rusak.docx', 'bukan zip'))->assertSessionHasErrors('document');
        $this->assertStringContainsString('File Word tidak valid', session('errors')->first('document'));
        $post(UploadedFile::fake()->create('lama.doc', 20, 'application/msword'))->assertSessionHasErrors('document');
        $this->assertStringContainsString('simpan ulang sebagai .docx', session('errors')->first('document'));
        $post(UploadedFile::fake()->createWithContent('kosong.pdf', $this->pdf(['Daftar hadir kelas XE1'])))->assertSessionHasErrors('document');
        $this->assertStringContainsString('Tidak ada soal yang dikenali', session('errors')->first('document'));
        $this->post(route('admin.question-import.store'), ['import_material' => 'topic:tidak-ada', 'document' => UploadedFile::fake()->createWithContent('a.pdf', $this->pdf(['1. Soal']))])->assertSessionHasErrors('import_material');

        $this->assertSame(0, QuestionDraft::query()->count());
    }

    public function test_ai_generation_validates_output_and_keeps_everything_as_drafts(): void
    {
        $this->fakeAi(['questions' => [
            ['type' => 'mc', 'category' => 'HOTS', 'points' => 3, 'prompt' => 'Larik [3, 8, 12, 20] dicari 12 dengan binary search. Indeks tengah pertama?', 'options' => ['0', '1', '2', '3'], 'correct_option' => 'B', 'pairs' => [], 'explanation' => 'Tengah = (0+3) div 2 = 1.'],
            ['type' => 'mc', 'category' => 'LOTS', 'points' => 1, 'prompt' => 'Kunci tidak valid', 'options' => ['x', 'y'], 'correct_option' => 'Z', 'pairs' => [], 'explanation' => ''],
            ['type' => 'tf', 'category' => 'LOTS', 'points' => 1, 'prompt' => 'Sequential search butuh data terurut.', 'options' => [], 'correct_option' => 'Salah', 'pairs' => [], 'explanation' => 'Tidak perlu terurut.'],
            ['type' => 'matching', 'category' => 'LOTS', 'points' => 2, 'prompt' => 'Jodohkan', 'options' => [], 'correct_option' => '', 'pairs' => [['left' => 'Hanya satu', 'right' => 'pasangan']], 'explanation' => ''],
        ]]);
        $this->actingAs($this->admin());

        $this->get(route('admin.quizzes.index'))->assertOk()->assertSee('Buat draf soal dengan AI')->assertDontSee('Fitur AI belum aktif')->assertDontSee('test-key-not-real');

        $this->post(route('admin.question-ai.store'), [
            'ai_material' => 'topic:searching', 'ai_count' => 4, 'ai_types' => ['mc', 'tf', 'matching'], 'ai_difficulty' => 'mixed', 'ai_source' => 'Ringkasan materi searching',
        ])->assertSessionHasNoErrors();

        $drafts = QuestionDraft::query()->orderBy('id')->get();
        $this->assertCount(4, $drafts);
        $this->assertSame(0, BankQuestion::query()->count());
        $this->assertSame(['ai', 'B', 'HOTS', 3], [$drafts[0]->source, $drafts[0]->payload['correct_answer'], $drafts[0]->payload['category'], $drafts[0]->payload['points']]);
        $this->assertNull($drafts[1]->payload['correct_answer']);
        $this->assertContains('Kunci jawaban dari AI tidak valid. Pilih kunci secara manual.', $drafts[1]->issues);
        $this->assertSame('S', $drafts[2]->payload['tf_answer']);
        $this->assertNotEmpty(array_filter($drafts[3]->issues, fn ($issue) => str_contains($issue, 'Jumlah pasangan')));

        $this->get(route('admin.question-drafts.show', $drafts[0]->batch))->assertOk()->assertSee('Buat ulang')->assertSee('Dibuat oleh AI');

        $this->post(route('admin.question-drafts.approve', $drafts[0]->batch), ['draft_ids' => $drafts->pluck('id')->all()])->assertSessionHasErrors('drafts');
        $this->assertSame(['ai', 'ai'], BankQuestion::query()->pluck('source')->all());
        $this->assertSame(0, Simulation::query()->count());

        // Buat ulang satu draf memakai tipe yang sama.
        $this->post(route('admin.question-drafts.regenerate', $drafts[1]))->assertSessionHasNoErrors();
        $this->assertSame('B', $drafts[1]->fresh()->payload['correct_answer']);

        $this->post(route('admin.question-ai.store'), ['ai_material' => 'topic:searching', 'ai_count' => 50, 'ai_types' => [], 'ai_difficulty' => 'sulit'])
            ->assertSessionHasErrors(['ai_count', 'ai_types', 'ai_difficulty']);
    }

    public function test_ai_shows_friendly_message_without_api_key_or_on_invalid_response(): void
    {
        config(['services.anthropic.key' => null]);
        $this->actingAs($this->admin());

        $this->get(route('admin.quizzes.index'))->assertOk()->assertSee('Fitur AI belum aktif')->assertDontSee('Buat draf soal</button>', false);
        $this->post(route('admin.question-ai.store'), ['ai_material' => 'topic:searching', 'ai_count' => 3, 'ai_types' => ['mc'], 'ai_difficulty' => 'LOTS'])
            ->assertSessionHasErrors(['ai' => 'Fitur AI belum aktif. Isi ANTHROPIC_API_KEY di file .env server lalu muat ulang halaman.']);

        $this->fakeAi(['bukan' => 'format soal']);
        $this->post(route('admin.question-ai.store'), ['ai_material' => 'topic:searching', 'ai_count' => 3, 'ai_types' => ['mc'], 'ai_difficulty' => 'LOTS'])
            ->assertSessionHasErrors(['ai' => 'AI tidak mengembalikan soal yang dapat dibaca. Coba lagi atau ubah pengaturan.']);

        $this->assertSame(0, QuestionDraft::query()->count());
    }

    public function test_edit_duplicate_preview_and_safe_delete(): void
    {
        $subject = Subject::factory()->create();
        $this->actingAs($this->admin());
        $this->post(route('admin.question-bank.store'), $this->mc())->assertSessionHasNoErrors();
        $question = BankQuestion::query()->firstOrFail();

        $this->put(route('admin.question-bank.update', $question), $this->base(['type' => 'tf', 'prompt' => 'Diubah menjadi benar/salah', 'tf_answer' => 'S']))->assertSessionHasNoErrors();
        $this->assertSame(['tf', 'S'], [$question->fresh()->type, $question->fresh()->correct_answer]);

        $this->get(route('admin.question-bank.show', $question))->assertOk()->assertSee('Diubah menjadi benar/salah')->assertSee('Kunci:')->assertSee('Salah');

        $this->post(route('admin.question-bank.duplicate', $question))->assertRedirect();
        $copy = BankQuestion::query()->latest('id')->firstOrFail();
        $this->assertSame(['draft', '(Salinan) Diubah menjadi benar/salah', 'S'], [$copy->status, $copy->prompt, $copy->correct_answer]);

        $this->post(route('admin.quizzes.store'), ['subject_id' => $subject->id, 'title' => 'Kuis Hapus', 'duration_minutes' => 5, 'question_ids' => [$question->id]])->assertSessionHasNoErrors();
        $this->get(route('admin.question-bank.edit', $question))->assertOk()->assertSee('tidak dapat dihapus')->assertDontSee('Hapus dari bank soal');
        $this->delete(route('admin.question-bank.destroy', $question))->assertSessionHasErrors('question');
        $this->assertModelExists($question);

        $this->get(route('admin.question-bank.edit', $copy))->assertOk()->assertSee('Hapus dari bank soal')->assertSee("confirm('Hapus soal ini", false);
        $this->delete(route('admin.question-bank.destroy', $copy))->assertRedirect(route('admin.quizzes.index'));
        $this->assertModelMissing($copy);
    }

    public function test_bank_list_searches_filters_and_paginates(): void
    {
        $this->actingAs($this->admin());
        foreach (range(1, 17) as $number) {
            BankQuestion::query()->create(['topic' => 'sorting', 'category' => 'LOTS', 'type' => 'mc', 'prompt' => 'Soal sorting nomor '.$number, 'choices' => ['A' => 'x', 'B' => 'y'], 'correct_answer' => 'A', 'points' => 1, 'status' => 'available']);
        }
        BankQuestion::query()->create(['topic' => 'searching', 'category' => 'HOTS', 'type' => 'tf', 'prompt' => 'Pernyataan binary search', 'choices' => ['B' => 'Benar', 'S' => 'Salah'], 'correct_answer' => 'B', 'points' => 2, 'status' => 'draft']);

        $this->get(route('admin.quizzes.index'))->assertOk()->assertSee('18 SOAL')->assertSee('HALAMAN 1 / 2');
        $this->get(route('admin.quizzes.index', ['page' => 2]))->assertOk()->assertSee('HALAMAN 2 / 2');
        $this->get(route('admin.quizzes.index', ['q' => 'binary']))->assertOk()->assertSee('Pernyataan binary search')->assertSee('1 SOAL');
        $this->get(route('admin.quizzes.index', ['type' => 'tf', 'category' => 'HOTS', 'status' => 'draft', 'material' => 'topic:searching']))->assertOk()->assertSee('Pernyataan binary search')->assertDontSee('Soal sorting nomor');
        $this->get(route('admin.quizzes.index', ['q' => '%']))->assertOk()->assertSee('Tidak ada soal yang cocok');
    }

    public function test_quiz_builder_combines_types_previews_publishes_and_grades_every_type(): void
    {
        $subject = Subject::factory()->create(['name' => 'Informatika']);
        $this->actingAs($this->admin());
        $this->post(route('admin.question-bank.store'), $this->mc(['points' => 2]))->assertSessionHasNoErrors();
        $this->post(route('admin.question-bank.store'), $this->base(['type' => 'tf', 'prompt' => 'Pernyataan benar', 'tf_answer' => 'B', 'points' => 1]))->assertSessionHasNoErrors();
        $this->post(route('admin.question-bank.store'), $this->matching(['points' => 3]))->assertSessionHasNoErrors();
        $ids = BankQuestion::query()->orderBy('id')->pluck('id')->all();

        $this->get(route('admin.quizzes.create'))->assertOk()->assertSee('data-points="3"', false)->assertSee('Menjodohkan');

        $this->post(route('admin.quizzes.store'), ['subject_id' => $subject->id, 'title' => 'Kuis Campuran', 'duration_minutes' => 15, 'max_attempts' => 2, 'question_ids' => $ids])
            ->assertRedirect();
        $quiz = Simulation::query()->where('title', 'Kuis Campuran')->firstOrFail();
        $this->assertFalse($quiz->is_published);
        $this->get(route('admin.quizzes.preview', $quiz))->assertOk()->assertSee('TOTAL POIN')->assertSee('>6<', false)->assertSee('DRAF')->assertSee('Kunci:');

        $student = $this->student();
        $this->actingAs($student)->get(route('student.practice'))->assertOk()->assertDontSee('Kuis Campuran');

        $this->actingAs($this->admin())->put(route('admin.quizzes.update', $quiz), ['duration_minutes' => 15, 'max_attempts' => 2, 'is_published' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($quiz->fresh()->is_published);

        $this->actingAs($student)->get(route('student.practice'))->assertOk()->assertSee('Kuis Campuran');
        $this->post(route('simulations.begin', $quiz))->assertRedirect();
        $attempt = Attempt::query()->where('user_id', $student->id)->firstOrFail();
        [$mc, $tf, $matching] = $quiz->questions()->orderBy('position')->get()->all();

        $page = $this->get(route('attempts.show', $attempt))->assertOk()
            ->assertSee('Jodohkan istilah berikut')->assertSee('Pilih pasangan')->assertSee('Membagi data terurut menjadi dua')
            ->assertDontSee('Pembahasan uji')->assertDontSee('correct_answer')->assertDontSee('answer_key');
        // ID pasangan dikirim sebagai pilihan, tetapi pemetaan kunci (L → r) tidak pernah ada di halaman.
        $this->assertStringNotContainsString(json_encode($matching->answer_key), $page->getContent());

        $wrongMatching = array_combine(array_keys($matching->answer_key), array_reverse(array_values($matching->answer_key)));
        $this->post(route('attempts.submit', $attempt), ['answers' => [
            $mc->id => 'E',
            $tf->id => 'S',
            $matching->id => $wrongMatching,
        ]])->assertRedirect(route('attempts.show', $attempt));
        $attempt->refresh();
        // MC benar (2 poin) dari 6 poin.
        $this->assertEquals(33.33, (float) $attempt->score);
        $this->assertSame([true, false, false], $attempt->answers()->orderBy('question_id')->pluck('is_correct')->map(fn ($value) => (bool) $value)->all());
        $this->get(route('attempts.show', $attempt))->assertOk()->assertSee('Jawaban benar:')->assertSee('Pembahasan uji');

        $this->post(route('simulations.begin', $quiz))->assertRedirect();
        $second = Attempt::query()->where('user_id', $student->id)->latest('id')->firstOrFail();
        $this->post(route('attempts.submit', $second), ['answers' => [$mc->id => 'E', $tf->id => 'B', $matching->id => $matching->answer_key]])->assertRedirect();
        $this->assertEquals(100.0, (float) $second->fresh()->score);

        // Jawaban di luar pilihan ditolak.
        $quiz->update(['max_attempts' => null]);
        $this->post(route('simulations.begin', $quiz));
        $third = Attempt::query()->where('user_id', $student->id)->latest('id')->firstOrFail();
        $this->post(route('attempts.submit', $third), ['answers' => [$matching->id => ['L1' => 'palsu']]])->assertSessionHasErrors('answers.'.$matching->id.'.L1');
    }

    public function test_students_and_guests_cannot_reach_admin_question_tools(): void
    {
        $this->actingAs($this->admin());
        $this->post(route('admin.question-bank.store'), $this->mc())->assertSessionHasNoErrors();
        $question = BankQuestion::query()->firstOrFail();
        $draft = QuestionDraft::query()->create(['batch' => (string) Str::uuid(), 'source' => 'import', 'batch_label' => 'x', 'payload' => ['prompt' => 'Draf'], 'status' => 'pending']);

        $this->actingAs($this->student());
        $this->get(route('admin.question-bank.show', $question))->assertForbidden();
        $this->get(route('admin.question-bank.edit', $question))->assertForbidden();
        $this->get(route('admin.quizzes.create'))->assertForbidden();
        $this->get(route('admin.question-drafts.show', $draft->batch))->assertForbidden();
        $this->post(route('admin.question-bank.store'), $this->mc())->assertForbidden();
        $this->post(route('admin.question-bank.duplicate', $question))->assertForbidden();
        $this->post(route('admin.question-import.store'), [])->assertForbidden();
        $this->post(route('admin.question-ai.store'), [])->assertForbidden();
        $this->post(route('admin.question-drafts.approve', $draft->batch), ['draft_ids' => [$draft->id]])->assertForbidden();
        $this->delete(route('admin.question-bank.destroy', $question))->assertForbidden();

        auth()->logout();
        $this->get(route('admin.quizzes.index'))->assertRedirect(route('login'));
        $this->assertSame(1, BankQuestion::query()->count());
        $this->assertSame('pending', $draft->fresh()->status);
    }
}
