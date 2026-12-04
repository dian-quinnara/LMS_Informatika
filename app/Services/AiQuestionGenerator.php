<?php

namespace App\Services;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\BadRequestException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use Anthropic\Core\Exceptions\RateLimitException;
use App\Support\QuestionKey;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Membuat draf soal Informatika dengan Claude (Anthropic Messages API, keluaran JSON terstruktur).
 * Kunci API hanya dibaca dari konfigurasi server (ANTHROPIC_API_KEY) dan tidak pernah dikirim ke browser.
 * Keluaran AI selalu divalidasi dan disimpan sebagai draf untuk ditinjau admin.
 */
class AiQuestionGenerator
{
    public const MAX_QUESTIONS = 10;

    public const DIFFICULTIES = ['LOTS' => 'LOTS', 'HOTS' => 'HOTS', 'mixed' => 'Campuran LOTS & HOTS'];

    public function isConfigured(): bool
    {
        return trim((string) config('services.anthropic.key')) !== '';
    }

    public function model(): string
    {
        return (string) config('services.anthropic.model', 'claude-opus-5-5');
    }

    /**
     * @param  list<string>  $types  subset dari mc, tf, matching
     * @return list<array{input: array<string, mixed>, issues: list<string>}>
     *
     * @throws RuntimeException pesan siap ditampilkan ke admin
     */
    public function generate(string $topic, ?string $source, int $count, array $types, string $difficulty, ?string $avoidPrompt = null): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Fitur AI belum aktif. Isi ANTHROPIC_API_KEY di file .env server lalu muat ulang halaman.');
        }

        $data = $this->requestJson($this->systemPrompt(), $this->userPrompt($topic, $source, $count, $types, $difficulty, $avoidPrompt));
        $items = $data['questions'] ?? null;

        if (! is_array($items) || $items === []) {
            throw new RuntimeException('AI tidak mengembalikan soal yang dapat dibaca. Coba lagi atau ubah pengaturan.');
        }

        return array_map(fn ($item) => $this->toDraft(is_array($item) ? $item : [], $types), array_slice(array_values($items), 0, $count));
    }

    /**
     * Panggil Messages API dan kembalikan JSON hasil keluaran terstruktur.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException
     */
    protected function requestJson(string $system, string $user): array
    {
        $client = new Client(
            apiKey: (string) config('services.anthropic.key'),
            requestOptions: ['timeout' => (float) config('services.anthropic.timeout', 120), 'maxRetries' => 1],
        );

        try {
            $message = $client->beta->messages->create(
                model: $this->model(),
                maxTokens: 16000,
                system: $system,
                messages: [['role' => 'user', 'content' => $user]],
                outputConfig: ['effort' => 'medium', 'format' => ['type' => 'json_schema', 'schema' => $this->schema()]],
                // Bila model menolak permintaan, API mencoba model cadangan secara otomatis.
                betas: ['server-side-fallback-2026-07-01'],
                fallbacks: 'default',
            );
        } catch (AuthenticationException|PermissionDeniedException) {
            throw new RuntimeException('Kunci API AI ditolak. Periksa nilai ANTHROPIC_API_KEY di .env.');
        } catch (RateLimitException) {
            throw new RuntimeException('Batas penggunaan AI sedang tercapai. Tunggu sebentar lalu coba lagi.');
        } catch (BadRequestException $exception) {
            Log::warning('AI question generation bad request', ['message' => $exception->getMessage()]);

            throw new RuntimeException('Permintaan ke AI tidak valid. Coba kurangi panjang teks sumber atau ubah pengaturan.');
        } catch (APIConnectionException) {
            throw new RuntimeException('Tidak dapat terhubung ke layanan AI (koneksi atau waktu habis). Coba lagi nanti.');
        } catch (APIStatusException $exception) {
            Log::warning('AI question generation failed', ['status' => $exception->getCode()]);

            throw new RuntimeException('Layanan AI sedang bermasalah. Coba lagi nanti.');
        } catch (Throwable $exception) {
            Log::error('AI question generation error', ['exception' => $exception::class]);

            throw new RuntimeException('Terjadi kesalahan saat menghubungi layanan AI. Coba lagi nanti.');
        }

        if ($message->stopReason === 'refusal') {
            throw new RuntimeException('AI menolak membuat soal untuk permintaan ini. Ubah topik atau teks sumber.');
        }
        if ($message->stopReason === 'max_tokens') {
            throw new RuntimeException('Jawaban AI terpotong karena terlalu panjang. Kurangi jumlah soal lalu coba lagi.');
        }

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $decoded = json_decode($block->text, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }

        throw new RuntimeException('Respons AI tidak berbentuk JSON yang valid. Coba lagi.');
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'questions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'type' => ['type' => 'string', 'enum' => ['mc', 'tf', 'matching']],
                            'category' => ['type' => 'string', 'enum' => ['LOTS', 'HOTS']],
                            'points' => ['type' => 'integer'],
                            'prompt' => ['type' => 'string'],
                            'options' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'correct_option' => ['type' => 'string'],
                            'pairs' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => ['left' => ['type' => 'string'], 'right' => ['type' => 'string']],
                                    'required' => ['left', 'right'],
                                    'additionalProperties' => false,
                                ],
                            ],
                            'explanation' => ['type' => 'string'],
                        ],
                        'required' => ['type', 'category', 'points', 'prompt', 'options', 'correct_option', 'pairs', 'explanation'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['questions'],
            'additionalProperties' => false,
        ];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
        Kamu membantu guru Informatika SMA kelas X di Indonesia menyusun draf soal kuis. Guru akan meninjau dan mengedit setiap soal sebelum dipakai.

        Tulis semua soal, pilihan, dan pembahasan dalam bahasa Indonesia yang baku dan jelas untuk siswa SMA.
        Soal harus relevan dengan Informatika, khususnya berpikir komputasional, algoritma, pseudocode, Sequential Search, Binary Search, dan algoritma pengurutan (Bubble, Selection, Insertion Sort).
        Bila guru memberi teks sumber, utamakan isi teks sumber dan jangan menambahkan fakta yang bertentangan dengannya.

        Kategori:
        - LOTS: mengingat dan memahami (definisi, ciri, langkah dasar).
        - HOTS: menerapkan, menganalisis, mengevaluasi. Gunakan kasus atau data konkret, misalnya menelusuri langkah algoritma pada larik tertentu, membandingkan efisiensi, atau mencari kesalahan pseudocode. Hindari soal hafalan untuk HOTS.

        Aturan tiap tipe:
        - mc (pilihan ganda): 4 atau 5 pilihan di "options" tanpa awalan huruf; "correct_option" berisi satu huruf A–E sesuai urutan pilihan; hanya satu jawaban benar; pengecoh masuk akal. "pairs" kosong.
        - tf (benar/salah): "prompt" berupa pernyataan; "options" kosong; "correct_option" berisi "Benar" atau "Salah". "pairs" kosong.
        - matching (menjodohkan): "prompt" berupa instruksi menjodohkan; 3–6 pasangan di "pairs" dengan "left" istilah/konsep dan "right" pasangan yang benar; isi kolom kanan tidak boleh sama satu sama lain; "options" kosong; "correct_option" kosong.

        "explanation" menjelaskan mengapa jawaban benar, 1–3 kalimat. "points" berupa saran poin 1–5 (HOTS umumnya lebih tinggi).
        Pastikan setiap kunci jawaban benar secara faktual dan dapat diverifikasi.
        PROMPT;
    }

    /**
     * @param  list<string>  $types
     */
    private function userPrompt(string $topic, ?string $source, int $count, array $types, string $difficulty, ?string $avoidPrompt): string
    {
        $typeNames = implode(', ', array_map(fn ($type) => $type.' ('.QuestionKey::label($type).')', $types));
        $difficultyText = match ($difficulty) {
            'LOTS' => 'semua soal LOTS',
            'HOTS' => 'semua soal HOTS',
            default => 'campuran LOTS dan HOTS dengan jumlah kurang lebih seimbang',
        };

        $prompt = "Buat {$count} soal tentang topik: {$topic}.\n"
            ."Tipe soal yang boleh dipakai: {$typeNames}".(count($types) > 1 ? ' (variasikan tipenya)' : '').".\n"
            ."Tingkat kesulitan: {$difficultyText}.\n";

        if ($avoidPrompt !== null) {
            $prompt .= "Buat soal yang berbeda dari soal berikut (jangan mengulang isi yang sama):\n<soal_sebelumnya>\n{$avoidPrompt}\n</soal_sebelumnya>\n";
        }

        if ($source !== null && trim($source) !== '') {
            $prompt .= "\nTeks sumber dari guru (gunakan sebagai acuan utama):\n<sumber>\n".trim($source)."\n</sumber>\n";
        }

        return $prompt;
    }

    /**
     * Validasi satu soal dari AI dan ubah menjadi isian draf beserta catatan pemeriksaan.
     *
     * @param  array<string, mixed>  $item
     * @param  list<string>  $types
     * @return array{input: array<string, mixed>, issues: list<string>}
     */
    public function toDraft(array $item, array $types): array
    {
        $issues = ['Dibuat oleh AI: periksa kebenaran soal, kunci, dan pembahasan sebelum disetujui.'];
        $type = in_array($item['type'] ?? null, ['mc', 'tf', 'matching'], true) ? $item['type'] : 'mc';
        $category = in_array($item['category'] ?? null, ['LOTS', 'HOTS'], true) ? $item['category'] : 'LOTS';
        $points = is_int($item['points'] ?? null) ? max(1, min(100, $item['points'])) : 1;

        if (! in_array($type, $types, true)) {
            $issues[] = 'Tipe soal tidak sesuai permintaan.';
        }

        $input = [
            'type' => $type,
            'category' => $category,
            'points' => $points,
            'prompt' => trim((string) ($item['prompt'] ?? '')),
            'explanation' => trim((string) ($item['explanation'] ?? '')),
        ];

        $correct = strtoupper(trim((string) ($item['correct_option'] ?? '')));
        if ($type === 'mc') {
            $options = array_values(array_filter(array_map(fn ($option) => trim((string) $option), (array) ($item['options'] ?? [])), fn ($option) => $option !== ''));
            $choices = array_fill_keys(QuestionKey::MC_KEYS, '');
            foreach (array_slice($options, 0, count(QuestionKey::MC_KEYS)) as $index => $option) {
                $choices[QuestionKey::MC_KEYS[$index]] = mb_substr($option, 0, 255);
            }
            $input['choices'] = $choices;
            $input['correct_answer'] = in_array($correct, QuestionKey::MC_KEYS, true) && $choices[$correct] !== '' ? $correct : null;
            if (count($options) < 2 || count($options) > count(QuestionKey::MC_KEYS)) {
                $issues[] = 'Jumlah pilihan dari AI tidak sesuai (harus 2–5).';
            }
            if ($input['correct_answer'] === null) {
                $issues[] = 'Kunci jawaban dari AI tidak valid. Pilih kunci secara manual.';
            }
        } elseif ($type === 'tf') {
            $input['tf_answer'] = match ($correct) {
                'BENAR', 'B', 'TRUE' => 'B',
                'SALAH', 'S', 'FALSE' => 'S',
                default => null,
            };
            if ($input['tf_answer'] === null) {
                $issues[] = 'Kunci benar/salah dari AI tidak valid. Pilih secara manual.';
            }
        } else {
            $input['pairs'] = array_values(array_map(
                fn ($pair) => ['left' => mb_substr(trim((string) ($pair['left'] ?? '')), 0, 255), 'right' => mb_substr(trim((string) ($pair['right'] ?? '')), 0, 255)],
                array_filter((array) ($item['pairs'] ?? []), 'is_array'),
            ));
            if (count($input['pairs']) < QuestionKey::MIN_PAIRS || count($input['pairs']) > QuestionKey::MAX_PAIRS) {
                $issues[] = 'Jumlah pasangan dari AI tidak sesuai (harus '.QuestionKey::MIN_PAIRS.'–'.QuestionKey::MAX_PAIRS.').';
            }
        }

        if ($input['prompt'] === '') {
            $issues[] = 'Teks soal kosong.';
        }

        return ['input' => $input, 'issues' => $issues];
    }
}
