@extends('layouts.app')

@section('title', 'Edit draf soal')

@section('content')
    <section class="page-heading">
        <div><span class="section-kicker">{{ mb_strtoupper(\App\Models\QuestionDraft::SOURCES[$draft->source] ?? $draft->source) }} · DRAF</span><h1>Edit draf soal</h1><p>Perbaiki teks, pilihan, dan kunci jawaban. Draf tetap belum masuk bank soal sampai disetujui di halaman tinjauan.</p></div>
        <a class="button button-quiet" href="{{ route('admin.question-drafts.show', $draft->batch) }}">Kembali ke tinjauan</a>
    </section>

    @if ($draft->needsReview())
        <div class="warning-message" role="alert">
            @foreach ($draft->issues as $issue){{ $issue }} @endforeach
        </div>
    @endif

    <section class="form-panel">
        <div class="panel-heading"><span class="panel-index panel-index-blue">01</span><div><span class="section-kicker">DRAF SOAL</span><h2>Periksa &amp; perbaiki</h2></div></div>
        <form method="POST" action="{{ route('admin.question-drafts.update', $draft) }}" class="form-stack">
            @csrf
            @method('PUT')
            @include('admin.quizzes.partials.question-fields', ['question' => null, 'withAttachment' => false, 'withStatus' => false])
            <button class="button button-primary" type="submit">Simpan draf</button>
        </form>
    </section>
@endsection
