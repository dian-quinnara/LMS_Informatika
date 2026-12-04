<?php

namespace App\Models;

use Database\Factories\QuestionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Question extends Model
{
    /** @use HasFactory<QuestionFactory> */
    use HasFactory;

    protected $fillable = ['simulation_id', 'bank_question_id', 'category', 'type', 'prompt', 'choices', 'correct_answer', 'answer_key', 'explanation', 'points', 'position', 'attachment_path', 'attachment_name', 'attachment_mime'];

    protected $hidden = ['correct_answer', 'answer_key'];

    protected function casts(): array
    {
        return ['choices' => 'array', 'answer_key' => 'array'];
    }

    public function simulation(): BelongsTo
    {
        return $this->belongsTo(Simulation::class);
    }

    public function bankQuestion(): BelongsTo
    {
        return $this->belongsTo(BankQuestion::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(Answer::class);
    }
}
