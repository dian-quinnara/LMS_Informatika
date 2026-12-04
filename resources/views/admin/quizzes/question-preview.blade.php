@extends('layouts.app')

@section('title', 'Pratinjau soal')

@section('content')
    <section class="page-heading">
        <div><span class="section-kicker">PRATINJAU SOAL · {{ $question->materialLabel() }}</span><h1>Pratinjau soal</h1><p>Tampilan seperti yang dilihat siswa. Kunci dan pembahasan hanya terlihat oleh admin dan baru ditampilkan ke siswa setelah kuis dikirim.</p></div>
        <div class="button-group">
            <a class="button button-primary" href="{{ route('admin.question-bank.edit', $question) }}">Edit soal</a>
            <a class="button button-quiet" href="{{ route('admin.quizzes.index') }}">Kembali ke Soal &amp; Kuis</a>
        </div>
    </section>

    @php($issues = $question->keyIssues())
    @if ($issues !== [])
        <div class="warning-message" role="alert">Soal belum dapat dipakai di kuis: {{ implode(' ', $issues) }}</div>
    @endif

    <section class="question-stack">
        @include('admin.quizzes.partials.question-display', ['item' => $question, 'number' => 1])
        @if ($question->attachment_path)
            <a class="text-link" href="{{ route('admin.question-bank.attachment', $question) }}" target="_blank" rel="noopener">Buka file soal: {{ $question->attachment_name }}</a>
        @endif
        <small class="optional">Status: {{ \App\Models\BankQuestion::STATUSES[$question->status] ?? $question->status }} · dipakai di {{ $question->quiz_questions_count }} kuis · dibuat {{ $question->created_at?->format('d M Y H:i') }}</small>
    </section>
@endsection
