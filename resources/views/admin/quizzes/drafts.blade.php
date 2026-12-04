@extends('layouts.app')

@section('title', 'Tinjau draf soal')

@section('content')
    @php
        $pending = $drafts->filter(fn ($draft) => $draft['model']->status === 'pending');
        $approved = $drafts->filter(fn ($draft) => $draft['model']->status === 'approved')->count();
        $rejected = $drafts->filter(fn ($draft) => $draft['model']->status === 'rejected')->count();
    @endphp
    <section class="page-heading">
        <div><span class="section-kicker">{{ mb_strtoupper(\App\Models\QuestionDraft::SOURCES[$source] ?? $source) }} · PRATINJAU</span><h1>Tinjau draf soal</h1><p>{{ $label }}. Draf belum masuk bank soal. Periksa setiap soal, perbaiki yang salah, lalu setujui soal yang benar. Soal dengan kunci belum lengkap tidak dapat disetujui.</p></div>
        <a class="button button-quiet" href="{{ route('admin.quizzes.index') }}">Kembali ke Soal &amp; Kuis</a>
    </section>

    <section class="stat-grid" aria-label="Ringkasan draf">
        <article class="stat-tile stat-yellow"><span>MENUNGGU</span><strong>{{ $pending->count() }}</strong><small>{{ $pending->where('valid', false)->count() }} belum lengkap</small></article>
        <article class="stat-tile stat-coral"><span>PERLU DIPERIKSA</span><strong>{{ $pending->filter(fn ($draft) => $draft['model']->needsReview())->count() }}</strong><small>ada catatan pembacaan</small></article>
        <article class="stat-tile stat-green"><span>DISETUJUI</span><strong>{{ $approved }}</strong><small>sudah masuk bank soal</small></article>
        <article class="stat-tile stat-blue"><span>DITOLAK</span><strong>{{ $rejected }}</strong><small>tidak disimpan</small></article>
    </section>

    <section class="content-section manage-lists">
        <div class="section-heading"><div><span class="section-kicker">DRAF</span><h2>Soal hasil {{ $source === 'ai' ? 'AI' : 'impor' }}</h2></div><span class="section-count">{{ $pending->count() }} MENUNGGU</span></div>
        @if ($pending->isEmpty())
            <div class="empty-state"><strong>Semua draf sudah ditinjau.</strong><span>Soal yang disetujui ada di bank soal dan dapat dipilih saat membuat kuis.</span></div>
        @else
            <form method="POST" action="{{ route('admin.question-drafts.approve', $batch) }}" class="form-stack" id="draft-review">
                @csrf
            </form>
            @foreach ($pending as $draft)
                @php
                    $model = $draft['model'];
                @endphp
                <article class="session-row">
                    <span><input type="checkbox" name="draft_ids[]" value="{{ $model->id }}" form="draft-review" aria-label="Pilih soal {{ $loop->iteration }}" @checked($draft['valid']) @disabled(! $draft['valid'])></span>
                    <div>
                        <strong>{{ $loop->iteration }}. {{ \Illuminate\Support\Str::limit($model->payload['prompt'] ?? '', 160) ?: '(teks soal kosong)' }}</strong>
                        <small>{{ $materialLabels[$model->payload['material'] ?? ''] ?? 'Materi belum dipilih' }} · {{ \App\Support\QuestionKey::label($model->payload['type'] ?? 'mc') }} · {{ $model->payload['category'] ?? 'LOTS' }} · {{ $model->payload['points'] ?? 1 }} poin · Kunci: {{ $draft['key'] }}</small>
                        @foreach ($model->issues ?? [] as $issue)<small>Catatan: {{ $issue }}</small>@endforeach
                        @foreach ($draft['errors'] as $error)<small>Belum lengkap: {{ $error }}</small>@endforeach
                    </div>
                    <span class="{{ $draft['valid'] && ! $model->needsReview() ? 'status-badge' : 'draft-badge' }}">{{ ! $draft['valid'] ? 'BELUM LENGKAP' : ($model->needsReview() ? 'PERIKSA' : 'SIAP') }}</span>
                    <span class="control-buttons">
                        <a class="text-link" href="{{ route('admin.question-drafts.edit', $model) }}">Edit</a>
                        @if ($source === 'ai')
                            <form method="POST" action="{{ route('admin.question-drafts.regenerate', $model) }}" data-single-submit>
                                @csrf
                                <button class="button button-quiet" type="submit">Buat ulang</button>
                            </form>
                        @endif
                    </span>
                </article>
            @endforeach
            <div class="button-group">
                <button class="button button-primary" type="submit" form="draft-review">Setujui &amp; simpan yang dipilih ke bank soal</button>
                <button class="button button-quiet" type="submit" form="draft-review" formaction="{{ route('admin.question-drafts.reject', $batch) }}" onclick="return confirm('Tolak draf yang dipilih? Draf yang ditolak tidak disimpan.')">Tolak yang dipilih</button>
            </div>
            <small class="optional">Soal yang belum lengkap tidak dapat dicentang sampai diedit. Soal yang disetujui berstatus Tersedia di bank soal, tetapi baru tampil ke siswa setelah dimasukkan ke kuis yang diterbitkan.</small>
        @endif
    </section>
@endsection
