@extends('layouts.app')

@section('title', 'Hasil simulasi')

@section('content')
    <section class="page-heading">
        <div><span class="section-kicker">HASIL SIMULASI · {{ $attempt->simulation->subject->name }}</span><h1>{{ $attempt->simulation->title }}</h1><p>Dikerjakan {{ $attempt->submitted_at?->format('d M Y, H:i') }}</p></div>
        <a class="button button-quiet" href="{{ route('student.practice') }}">Kembali ke Latihan &amp; Kuis</a>
    </section>
    <section class="result-banner"><span>NILAI AKHIR</span><strong>{{ number_format((float) $attempt->score, 0) }}<small>%</small></strong><p>{{ $attempt->answers->where('is_correct', true)->count() }} dari {{ $attempt->answers->count() }} jawaban benar</p></section>
    <section class="content-section">
        <div class="section-heading"><div><span class="section-kicker">TINJAUAN</span><h2>Jawabanmu</h2></div></div>
        @foreach ($attempt->answers as $answer)
            <article class="list-row result-row"><div><strong>{{ $answer->question->prompt }}</strong>@if ($answer->question->attachment_path)<small><a class="text-link" href="{{ route('questions.attachment', $answer->question) }}" target="_blank" rel="noopener">File soal: {{ $answer->question->attachment_name }}</a></small>@endif<small>Jawabanmu: {{ \App\Support\QuestionKey::describeAnswer($answer->question->type, $answer->question->choices, $answer->answer) }}</small>@unless ($answer->is_correct)<small>Jawaban benar: {{ \App\Support\QuestionKey::describeKey($answer->question->type, $answer->question->choices, $answer->question->correct_answer, $answer->question->answer_key) }}</small>@endunless @if ($answer->question->explanation)<small>Pembahasan: {{ $answer->question->explanation }}</small>@endif </div><span class="{{ $answer->is_correct ? 'status-badge' : 'draft-badge' }}">{{ $answer->is_correct ? 'Benar' : 'Belum tepat' }}</span></article>
        @endforeach
    </section>
@endsection