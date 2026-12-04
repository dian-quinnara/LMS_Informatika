<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tipe soal (pilihan ganda, benar/salah, menjodohkan), kunci jawaban menjodohkan,
 * status bank soal, dan tabel draf untuk hasil impor dokumen serta AI.
 * Hanya menambah kolom/tabel; soal lama otomatis bertipe pilihan ganda dan berstatus tersedia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_questions', function (Blueprint $table) {
            $table->string('type', 20)->default('mc')->after('category')->index();
            $table->json('answer_key')->nullable()->after('correct_answer');
            $table->string('status', 20)->default('available')->after('points')->index();
            $table->string('source', 20)->default('manual')->after('status');
        });

        Schema::table('questions', function (Blueprint $table) {
            $table->string('type', 20)->default('mc')->after('category');
            $table->json('answer_key')->nullable()->after('correct_answer');
        });

        Schema::create('question_drafts', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch')->index();
            $table->string('source', 20);
            $table->string('batch_label', 200)->nullable();
            $table->json('payload');
            $table->json('issues')->nullable();
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('bank_question_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_drafts');

        Schema::table('questions', function (Blueprint $table) {
            $table->dropColumn(['type', 'answer_key']);
        });

        Schema::table('bank_questions', function (Blueprint $table) {
            $table->dropIndex(['type']);
            $table->dropIndex(['status']);
            $table->dropColumn(['type', 'answer_key', 'status', 'source']);
        });
    }
};
