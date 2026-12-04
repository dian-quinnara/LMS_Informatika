<?php

namespace App\Services;

use App\Models\BankQuestion;
use App\Support\QuestionKey;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validasi isian editor soal (manual, draf impor, draf AI) menjadi atribut bank soal.
 */
class QuestionBankWriter
{
    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function attributes(array $input): array
    {
        $materialKeys = BankQuestion::materialOptions()->flatMap(fn (array $options) => array_keys($options))->all();

        $validator = Validator::make($input, [
            'material' => ['required', 'string', Rule::in($materialKeys)],
            'category' => ['required', Rule::in(BankQuestion::CATEGORIES)],
            'prompt' => ['required', 'string', 'max:2000'],
            'explanation' => ['nullable', 'string', 'max:3000'],
            'points' => ['required', 'integer', 'min:1', 'max:100'],
            'status' => ['nullable', Rule::in(array_keys(BankQuestion::STATUSES))],
        ], [
            'material.required' => 'Pilih materi untuk soal ini.',
            'material.in' => 'Pilih materi dari daftar yang tersedia.',
            'category.required' => 'Pilih kategori LOTS atau HOTS.',
            'category.in' => 'Kategori harus LOTS atau HOTS.',
            'prompt.required' => 'Tulis teks pertanyaan.',
            'points.required' => 'Isi poin soal.',
        ]);

        // Kumpulkan kesalahan isian umum dan kunci jawaban sekaligus agar admin melihat semuanya.
        $key = null;
        $errors = $validator->errors();
        try {
            $key = QuestionKey::fromInput($input);
        } catch (ValidationException $exception) {
            $errors->merge($exception->errors());
        }
        if ($errors->isNotEmpty()) {
            throw ValidationException::withMessages($errors->toArray());
        }
        $validated = $validator->validated();

        [$type, $value] = explode(':', $validated['material'], 2);

        return [
            'topic' => $type === 'topic' ? $value : null,
            'material_id' => $type === 'material' ? (int) $value : null,
            'category' => $validated['category'],
            'prompt' => trim($validated['prompt']),
            'explanation' => isset($validated['explanation']) ? trim($validated['explanation']) : null,
            'points' => (int) $validated['points'],
            'status' => $validated['status'] ?? 'available',
            ...$key,
        ];
    }
}
