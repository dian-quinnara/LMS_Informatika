@extends('layouts.app')

@section('title', 'Pratinjau kuis')

@section('content')
    <section class="page-heading">
        <div><span class="section-kicker">PRATINJAU KUIS · {{ $quiz->subject?->name }} · {{ $quiz->is_published ? 'TERBIT' : 'DRAF' }}</span><h1>{{ $quiz->title }}</h1><p>{{ $quiz->description ?: 'Tampilan soal seperti yang dilihat siswa. Kunci dan pembahasan di bawah tiap soal hanya terlihat oleh admin.' }}</p></div>
        <a class="button button-quiet" href="{{ route('admin.quizzes.index') }}">Kembali ke Soal &amp; Kuis</a>
    </section>

    <section class="stat-grid" aria-label="Ringkasan kuis">
        <article class="stat-tile stat-green"><span>SOAL</span><strong>{{ $quiz->questions->count() }}</strong><small>{{ $quiz->questions->groupBy('type')->map->count()->map(fn ($count, $type) => $count.' '.mb_strtolower(\App\Support\QuestionKey::label($type)))->implode(' · ') }}</small></article>
        <article class="stat-tile stat-yellow"><span>TOTAL POIN</span><strong>{{ $totalPoints }}</strong><small>nilai akhir dihitung dalam persen</small></article>
        <article class="stat-tile stat-coral"><span>WAKTU</span><strong>{{ $quiz->duration_minutes }}</strong><small>menit</small></article>
        <article class="stat-tile stat-blue"><span>PERCOBAAN</span><strong>{{ $quiz->max_attempts ?? '∞' }}</strong><small>{{ $quiz->attempts_count }} pengerjaan siswa</small></article>
    </section>

    <section class="form-panel">
        <div class="panel-heading"><span class="panel-index panel-index-blue">01</span><div><span class="section-kicker">PUBLIKASI</span><h2>Waktu, batas percobaan &amp; status</h2></div></div>
        <form method="POST" action="{{ route('admin.quizzes.update', $quiz) }}" class="form-stack">
            @csrf
            @method('PUT')
            <div class="form-inline">
                <div><label class="field-label" for="preview-duration">Waktu (menit)</label><input id="preview-duration" name="duration_minutes" type="number" min="1" max="240" value="{{ $quiz->duration_minutes }}" required></div>
                <div><label class="field-label" for="preview-attempts">Batas percobaan <span class="optional">KOSONG = TANPA BATAS</span></label><input id="preview-attempts" name="max_attempts" type="number" min="1" max="20" value="{{ $quiz->max_attempts }}"></div>
            </div>
            <label class="check-line"><input type="checkbox" name="is_published" value="1" @checked($quiz->is_published)> Terbitkan: kuis tampil di menu Latihan &amp; Kuis siswa</label>
            <button class="button button-primary" type="submit">Simpan pengaturan</button>
        </form>
    </section>

    <section class="question-stack">
        @forelse ($quiz->questions as $question)
            @include('admin.quizzes.partials.question-display', ['item' => $question, 'number' => $loop->iteration])
        @empty
            <div class="empty-state"><strong>Kuis ini belum punya soal.</strong><span>Buat kuis baru dari bank soal.</span></div>
        @endforelse
    </section>
@endsection
