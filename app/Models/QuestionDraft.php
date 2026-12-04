<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Soal hasil impor dokumen atau AI yang belum masuk bank soal.
 * payload berisi isian formulir editor (material, type, prompt, choices, pairs, ...).
 * Soal baru masuk bank soal setelah admin meninjau dan menyetujuinya.
 */
class QuestionDraft extends Model
{
    public const SOURCES = ['import' => 'Impor dokumen', 'ai' => 'Draf AI'];

    protected $fillable = ['batch', 'source', 'batch_label', 'payload', 'issues', 'status', 'bank_question_id', 'created_by'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'issues' => 'array'];
    }

    public function bankQuestion(): BelongsTo
    {
        return $this->belongsTo(BankQuestion::class);
    }

    public function needsReview(): bool
    {
        return ($this->issues ?? []) !== [];
    }
}
