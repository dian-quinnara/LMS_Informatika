<?php

namespace App\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Aturan tiap tipe soal: validasi isian admin, kelengkapan kunci jawaban,
 * tampilan untuk siswa (tanpa kunci), dan penilaian otomatis.
 *
 * Bentuk penyimpanan (kolom choices / correct_answer / answer_key):
 * - mc       : {"A": "...", "B": "..."} / "B" / null
 * - tf       : {"B": "Benar", "S": "Salah"} / "B" atau "S" / null
 * - matching : {"left": {"L1": "..."}, "right": {"r8k2qa": "..."}} / "PAIR" / {"L1": "r8k2qa"}
 *   ID kolom B acak sehingga urutan dan ID tidak membocorkan pasangan yang benar.
 */
class QuestionKey
{
    public const TYPES = ['mc' => 'Pilihan ganda', 'tf' => 'Benar/Salah', 'matching' => 'Menjodohkan'];

    public const MC_KEYS = ['A', 'B', 'C', 'D', 'E'];

    public const TF_CHOICES = ['B' => 'Benar', 'S' => 'Salah'];

    public const MATCHING_ANSWER = 'PAIR';

    public const MIN_PAIRS = 2;

    public const MAX_PAIRS = 8;

    public static function label(?string $type): string
    {
        return self::TYPES[$type ?? 'mc'] ?? self::TYPES['mc'];
    }

    /**
     * Validasi isian formulir/draf dan ubah ke bentuk penyimpanan.
     *
     * @param  array<string, mixed>  $input
     * @return array{type: string, choices: array<string, mixed>, correct_answer: string, answer_key: array<string, string>|null}
     *
     * @throws ValidationException
     */
    public static function fromInput(array $input): array
    {
        $type = $input['type'] ?? 'mc';
        Validator::make(['type' => $type], ['type' => ['required', Rule::in(array_keys(self::TYPES))]], [
            'type.in' => 'Pilih tipe soal: pilihan ganda, benar/salah, atau menjodohkan.',
        ])->validate();

        return match ($type) {
            'tf' => self::tfFromInput($input),
            'matching' => self::matchingFromInput($input),
            default => self::mcFromInput($input),
        };
    }

    /**
     * Masalah kunci jawaban pada soal tersimpan; kosong berarti siap dipakai di kuis.
     *
     * @param  array<string, mixed>|null  $choices
     * @param  array<string, mixed>|null  $answerKey
     * @return list<string>
     */
    public static function issues(?string $type, ?array $choices, ?string $correct, ?array $answerKey): array
    {
        $choices ??= [];

        return match ($type ?? 'mc') {
            'tf' => array_key_exists((string) $correct, self::TF_CHOICES) ? [] : ['Kunci benar/salah belum dipilih.'],
            'matching' => self::matchingIssues($choices, $answerKey),
            default => match (true) {
                count(array_filter($choices, fn ($text) => is_string($text) && trim($text) !== '')) < 2 => ['Pilihan jawaban minimal dua.'],
                ! array_key_exists((string) $correct, $choices) => ['Kunci jawaban belum dipilih atau tidak ada di pilihan.'],
                default => [],
            },
        };
    }

    /**
     * Ubah soal tersimpan kembali ke isian formulir (untuk edit, duplikat, dan draf).
     *
     * @param  array<string, mixed>|null  $choices
     * @param  array<string, mixed>|null  $answerKey
     * @return array<string, mixed>
     */
    public static function toInput(?string $type, ?array $choices, ?string $correct, ?array $answerKey): array
    {
        $type ??= 'mc';
        $choices ??= [];

        return match ($type) {
            'tf' => ['type' => 'tf', 'tf_answer' => $correct],
            'matching' => ['type' => 'matching', 'pairs' => collect($choices['left'] ?? [])
                ->map(fn ($left, $leftId) => ['left' => $left, 'right' => $choices['right'][$answerKey[$leftId] ?? ''] ?? ''])
                ->values()->all()],
            default => ['type' => 'mc', 'choices' => $choices, 'correct_answer' => $correct],
        };
    }

    /**
     * Pilihan untuk siswa. Kolom B soal menjodohkan diacak secara tetap per percobaan.
     *
     * @param  array<string, mixed>|null  $choices
     * @return array<string, mixed>
     */
    public static function studentOptions(?string $type, ?array $choices, int|string $seed): array
    {
        $choices ??= [];

        if (($type ?? 'mc') !== 'matching') {
            return $choices;
        }

        $right = $choices['right'] ?? [];
        uksort($right, fn ($a, $b) => strcmp(md5($seed.'|'.$a), md5($seed.'|'.$b)));

        return ['left' => $choices['left'] ?? [], 'right' => $right];
    }

    /**
     * Aturan validasi jawaban siswa untuk satu soal.
     *
     * @param  array<string, mixed>|null  $choices
     * @return array<string, mixed>
     */
    public static function answerRules(string $field, ?string $type, ?array $choices): array
    {
        $choices ??= [];

        if (($type ?? 'mc') !== 'matching') {
            return [$field => ['nullable', 'string', Rule::in(array_keys($choices))]];
        }

        $rules = [$field => ['nullable', 'array']];
        foreach (array_keys($choices['left'] ?? []) as $leftId) {
            $rules[$field.'.'.$leftId] = ['nullable', 'string', Rule::in(array_keys($choices['right'] ?? []))];
        }

        return $rules;
    }

    /**
     * Simpan jawaban siswa sebagai teks (JSON untuk menjodohkan).
     */
    public static function encodeAnswer(?string $type, mixed $answer): ?string
    {
        if (($type ?? 'mc') === 'matching') {
            $pairs = array_filter(is_array($answer) ? $answer : [], fn ($value) => is_string($value) && $value !== '');

            return $pairs === [] ? null : json_encode($pairs, JSON_UNESCAPED_UNICODE);
        }

        return is_string($answer) && $answer !== '' ? $answer : null;
    }

    /**
     * Penilaian otomatis. Menjodohkan dinilai benar bila semua pasangan tepat.
     *
     * @param  array<string, mixed>|null  $answerKey
     */
    public static function isCorrect(?string $type, ?string $correct, ?array $answerKey, ?string $storedAnswer): bool
    {
        if ($storedAnswer === null) {
            return false;
        }

        if (($type ?? 'mc') !== 'matching') {
            return $storedAnswer === $correct;
        }

        $given = json_decode($storedAnswer, true);
        if (! is_array($given) || $answerKey === null || $answerKey === []) {
            return false;
        }

        foreach ($answerKey as $leftId => $rightId) {
            if (($given[$leftId] ?? null) !== $rightId) {
                return false;
            }
        }

        return true;
    }

    /**
     * Teks jawaban siswa untuk halaman hasil.
     *
     * @param  array<string, mixed>|null  $choices
     */
    public static function describeAnswer(?string $type, ?array $choices, ?string $storedAnswer): string
    {
        if ($storedAnswer === null) {
            return 'Tidak dijawab';
        }

        if (($type ?? 'mc') !== 'matching') {
            return $choices[$storedAnswer] ?? 'Pilihan tidak tersedia';
        }

        $given = json_decode($storedAnswer, true) ?: [];

        return collect($choices['left'] ?? [])
            ->map(fn ($left, $leftId) => $left.' → '.($choices['right'][$given[$leftId] ?? ''] ?? '—'))
            ->implode('; ');
    }

    /**
     * Ringkasan kunci jawaban untuk admin.
     *
     * @param  array<string, mixed>|null  $choices
     * @param  array<string, mixed>|null  $answerKey
     */
    public static function describeKey(?string $type, ?array $choices, ?string $correct, ?array $answerKey): string
    {
        return match ($type ?? 'mc') {
            'tf' => self::TF_CHOICES[$correct] ?? '—',
            'matching' => collect($choices['left'] ?? [])
                ->map(fn ($left, $leftId) => $left.' → '.($choices['right'][$answerKey[$leftId] ?? ''] ?? '—'))
                ->implode('; '),
            default => $correct ? $correct.'. '.($choices[$correct] ?? '') : '—',
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{type: string, choices: array<string, string>, correct_answer: string, answer_key: null}
     */
    private static function mcFromInput(array $input): array
    {
        $choices = collect(self::MC_KEYS)
            ->mapWithKeys(fn ($key) => [$key => trim((string) ($input['choices'][$key] ?? ''))])
            ->all();
        $filled = array_keys(array_filter($choices, fn ($text) => $text !== ''));

        Validator::make(['choices' => $input['choices'] ?? null, 'correct_answer' => $input['correct_answer'] ?? null], [
            'choices' => ['required', 'array:'.implode(',', self::MC_KEYS)],
            'choices.*' => ['nullable', 'string', 'max:255'],
            'correct_answer' => ['required', Rule::in(self::MC_KEYS)],
        ], [
            'choices.required' => 'Isi pilihan jawaban.',
            'correct_answer.required' => 'Pilih kunci jawaban.',
            'correct_answer.in' => 'Kunci jawaban harus salah satu dari A–E.',
        ])->after(function ($validator) use ($filled, $input): void {
            if (count($filled) < 2) {
                $validator->errors()->add('choices', 'Pilihan ganda membutuhkan minimal dua pilihan jawaban.');
            } elseif ($filled !== array_slice(self::MC_KEYS, 0, count($filled))) {
                $validator->errors()->add('choices', 'Isi pilihan secara berurutan mulai dari A tanpa melompati huruf.');
            }
            if (in_array($input['correct_answer'] ?? null, self::MC_KEYS, true) && ! in_array($input['correct_answer'], $filled, true)) {
                $validator->errors()->add('correct_answer', 'Kunci jawaban harus menunjuk pilihan yang sudah diisi.');
            }
        })->validate();

        return [
            'type' => 'mc',
            'choices' => array_intersect_key($choices, array_flip($filled)),
            'correct_answer' => (string) $input['correct_answer'],
            'answer_key' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{type: string, choices: array<string, string>, correct_answer: string, answer_key: null}
     */
    private static function tfFromInput(array $input): array
    {
        Validator::make(['tf_answer' => $input['tf_answer'] ?? null], [
            'tf_answer' => ['required', Rule::in(array_keys(self::TF_CHOICES))],
        ], [
            'tf_answer.required' => 'Pilih kunci jawaban: Benar atau Salah.',
            'tf_answer.in' => 'Kunci jawaban harus Benar atau Salah.',
        ])->validate();

        return ['type' => 'tf', 'choices' => self::TF_CHOICES, 'correct_answer' => (string) $input['tf_answer'], 'answer_key' => null];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{type: string, choices: array<string, array<string, string>>, correct_answer: string, answer_key: array<string, string>}
     */
    private static function matchingFromInput(array $input): array
    {
        $pairs = collect(is_array($input['pairs'] ?? null) ? $input['pairs'] : [])
            ->map(fn ($pair) => ['left' => trim((string) ($pair['left'] ?? '')), 'right' => trim((string) ($pair['right'] ?? ''))])
            ->reject(fn ($pair) => $pair['left'] === '' && $pair['right'] === '')
            ->values();

        Validator::make(['pairs' => $pairs->all()], [
            'pairs' => ['array', 'min:'.self::MIN_PAIRS, 'max:'.self::MAX_PAIRS],
            'pairs.*.left' => ['required', 'string', 'max:255', 'distinct:ignore_case'],
            'pairs.*.right' => ['required', 'string', 'max:255', 'distinct:ignore_case'],
        ], [
            'pairs.min' => 'Soal menjodohkan membutuhkan minimal '.self::MIN_PAIRS.' pasangan.',
            'pairs.max' => 'Soal menjodohkan maksimal '.self::MAX_PAIRS.' pasangan.',
            'pairs.*.left.required' => 'Setiap pasangan harus punya isi kolom A.',
            'pairs.*.right.required' => 'Setiap pasangan harus punya isi kolom B.',
            'pairs.*.left.distinct' => 'Isi kolom A tidak boleh sama.',
            'pairs.*.right.distinct' => 'Isi kolom B tidak boleh sama agar penilaian tidak ambigu.',
        ])->validate();

        $left = [];
        $right = [];
        $key = [];
        foreach ($pairs as $index => $pair) {
            $leftId = 'L'.($index + 1);
            do {
                $rightId = 'r'.Str::lower(Str::random(6));
            } while (isset($right[$rightId]));
            $left[$leftId] = $pair['left'];
            $right[$rightId] = $pair['right'];
            $key[$leftId] = $rightId;
        }

        return ['type' => 'matching', 'choices' => ['left' => $left, 'right' => $right], 'correct_answer' => self::MATCHING_ANSWER, 'answer_key' => $key];
    }

    /**
     * @param  array<string, mixed>  $choices
     * @param  array<string, mixed>|null  $answerKey
     * @return list<string>
     */
    private static function matchingIssues(array $choices, ?array $answerKey): array
    {
        $left = $choices['left'] ?? [];
        $right = $choices['right'] ?? [];

        if (count($left) < self::MIN_PAIRS) {
            return ['Soal menjodohkan membutuhkan minimal '.self::MIN_PAIRS.' pasangan.'];
        }

        foreach (array_keys($left) as $leftId) {
            if (! isset($answerKey[$leftId], $right[$answerKey[$leftId]])) {
                return ['Pasangan kunci jawaban belum lengkap.'];
            }
        }

        return [];
    }
}
