@extends('layouts.app')

@section('title', 'Kelola soal & kuis')

@section('content')
    <section class="page-heading">
        <div><span class="section-kicker">KELOLA SOAL &amp; KUIS</span><h1>Bank soal &amp; kuis</h1><p>Buat soal pilihan ganda, benar/salah, dan menjodohkan secara manual, impor dari PDF/Word, atau minta draf dari AI. Susun kuis dari soal yang sudah siap.</p></div>
        <div class="button-group">
            <a class="button button-primary" href="{{ route('admin.quizzes.create') }}">Buat kuis</a>
            <a class="button button-quiet" href="{{ route('admin.results.index') }}">Hasil &amp; analisis</a>
        </div>
    </section>

    <section class="stat-grid" aria-label="Ringkasan bank soal">
        <article class="stat-tile stat-green"><span>BANK SOAL</span><strong>{{ $categoryCounts->sum() }}</strong><small>{{ $typeCounts['mc'] ?? 0 }} pilihan ganda · {{ $typeCounts['tf'] ?? 0 }} benar/salah · {{ $typeCounts['matching'] ?? 0 }} menjodohkan</small></article>
        <article class="stat-tile stat-yellow"><span>SOAL LOTS</span><strong>{{ $categoryCounts['LOTS'] ?? 0 }}</strong><small>berpikir tingkat rendah</small></article>
        <article class="stat-tile stat-coral"><span>SOAL HOTS</span><strong>{{ $categoryCounts['HOTS'] ?? 0 }}</strong><small>berpikir tingkat tinggi</small></article>
        <article class="stat-tile stat-blue"><span>KUIS</span><strong>{{ $quizzes->count() }}</strong><small>kuis &amp; simulasi tersimpan</small></article>
    </section>

    <div class="management-grid">
        <section class="form-panel">
            <div class="panel-heading"><span class="panel-index panel-index-blue">01</span><div><span class="section-kicker">BANK SOAL</span><h2>Tambah soal &amp; topik</h2></div></div>
            <form method="POST" action="{{ route('admin.question-bank.store') }}" class="form-stack" enctype="multipart/form-data" data-single-submit>
                @csrf
                @include('admin.quizzes.partials.question-fields', ['question' => null, 'values' => []])
                <button class="button button-primary" type="submit">Simpan ke bank soal</button>
            </form>
        </section>

        <section class="form-panel">
            <div class="panel-heading"><span class="panel-index panel-index-yellow">02</span><div><span class="section-kicker">IMPOR DOKUMEN</span><h2>Impor soal dari PDF/Word</h2></div></div>
            <form method="POST" action="{{ route('admin.question-import.store') }}" class="form-stack" enctype="multipart/form-data" data-single-submit>
                @csrf
                @include('admin.quizzes.partials.material-select', ['name' => 'import_material', 'id' => 'import-material'])
                <label class="field-label" for="import-document">File soal (.pdf atau .docx, maks. 10 MB)</label>
                <input id="import-document" name="document" type="file" accept=".pdf,.docx,.doc,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/msword" required>
                <small class="optional">Soal tidak langsung disimpan. Hasil pembacaan tampil sebagai pratinjau untuk diperiksa, diedit, lalu disetujui. Format yang dikenali: nomor soal "1.", pilihan "a." sampai "e.", baris "Kunci: B", "Pembahasan: ...", pasangan "istilah = definisi" untuk soal menjodohkan, atau tabel "Kunci Jawaban" di akhir dokumen. File .doc lama perlu disimpan ulang sebagai .docx.</small>
                <button class="button button-primary" type="submit">Baca dan tampilkan pratinjau</button>
            </form>

            <div class="panel-heading"><span class="panel-index panel-index-coral">03</span><div><span class="section-kicker">DRAF AI</span><h2>Buat draf soal dengan AI</h2></div></div>
            @if ($aiConfigured)
                <form method="POST" action="{{ route('admin.question-ai.store') }}" class="form-stack" data-single-submit>
                    @csrf
                    @include('admin.quizzes.partials.material-select', ['name' => 'ai_material', 'id' => 'ai-material'])
                    <label class="field-label" for="ai-source">Teks sumber / ringkasan materi <span class="optional">OPSIONAL · MAKS. 20.000 KARAKTER</span></label>
                    <textarea id="ai-source" name="ai_source" rows="4" maxlength="20000" placeholder="Tempel ringkasan materi agar soal sesuai dengan yang diajarkan">{{ old('ai_source') }}</textarea>
                    <div class="form-inline">
                        <div><label class="field-label" for="ai-count">Jumlah soal</label><input id="ai-count" name="ai_count" type="number" min="1" max="{{ \App\Services\AiQuestionGenerator::MAX_QUESTIONS }}" value="{{ old('ai_count', 5) }}" required></div>
                        <div>
                            <label class="field-label" for="ai-difficulty">Tingkat</label>
                            <select id="ai-difficulty" name="ai_difficulty">
                                @foreach (\App\Services\AiQuestionGenerator::DIFFICULTIES as $value => $label)
                                    <option value="{{ $value }}" @selected(old('ai_difficulty', 'mixed') === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <span class="field-label">Tipe soal</span>
                    @foreach (\App\Support\QuestionKey::TYPES as $type => $label)
                        <label class="check-line"><input type="checkbox" name="ai_types[]" value="{{ $type }}" @checked(in_array($type, old('ai_types', ['mc']), true))> {{ $label }}</label>
                    @endforeach
                    <small class="optional">Bahasa Indonesia · model {{ $aiModel }}. Teks materi dikirim ke layanan AI (Anthropic) tanpa data siswa. Hasil selalu berupa draf yang harus ditinjau.</small>
                    <button class="button button-primary" type="submit">Buat draf soal</button>
                </form>
            @else
                <div class="empty-state"><strong>Fitur AI belum aktif.</strong><span>Isi <code>ANTHROPIC_API_KEY</code> di file <code>.env</code> server untuk mengaktifkan draf soal AI. Pembuatan soal manual dan impor dokumen tetap dapat dipakai.</span></div>
            @endif
        </section>
    </div>

    @if ($draftBatches->isNotEmpty())
        <section class="content-section manage-lists">
            <div class="section-heading"><div><span class="section-kicker">MENUNGGU TINJAUAN</span><h2>Draf impor &amp; AI</h2></div><span class="section-count">{{ $draftBatches->sum('total') }} DRAF</span></div>
            @foreach ($draftBatches as $batch)
                <article class="session-row">
                    <div><strong>{{ $batch->batch_label }}</strong><small>{{ \App\Models\QuestionDraft::SOURCES[$batch->source] ?? $batch->source }} · {{ $batch->total }} soal belum ditinjau · {{ \Illuminate\Support\Carbon::parse($batch->created_at)->format('d M Y H:i') }}</small></div>
                    <span class="draft-badge">DRAF</span>
                    <a class="text-link" href="{{ route('admin.question-drafts.show', $batch->batch) }}">Tinjau <span aria-hidden="true">&#8594;</span></a>
                </article>
            @endforeach
        </section>
    @endif

    <section class="content-section manage-lists">
        <div class="section-heading"><div><span class="section-kicker">BANK SOAL</span><h2>Daftar soal</h2></div><span class="section-count">{{ $questions->total() }} SOAL</span></div>
        <form method="GET" action="{{ route('admin.quizzes.index') }}" class="form-panel form-stack">
            <label class="field-label" for="filter-q">Cari teks soal</label>
            <input id="filter-q" name="q" value="{{ $filters['q'] }}" maxlength="100" placeholder="Mis. binary search">
            <div class="form-inline">
                <div>
                    <label class="field-label" for="filter-material">Materi</label>
                    <select id="filter-material" name="material">
                        <option value="">Semua materi</option>
                        @foreach ($materialOptions as $group => $options)
                            <optgroup label="{{ $group }}">
                                @foreach ($options as $value => $label)
                                    <option value="{{ $value }}" @selected($filters['material'] === $value)>{{ $label }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="field-label" for="filter-type">Tipe</label>
                    <select id="filter-type" name="type">
                        <option value="">Semua tipe</option>
                        @foreach (\App\Support\QuestionKey::TYPES as $type => $label)
                            <option value="{{ $type }}" @selected($filters['type'] === $type)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="field-label" for="filter-category">Kategori</label>
                    <select id="filter-category" name="category">
                        <option value="">LOTS &amp; HOTS</option>
                        @foreach (\App\Models\BankQuestion::CATEGORIES as $category)
                            <option value="{{ $category }}" @selected($filters['category'] === $category)>{{ $category }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="field-label" for="filter-status">Status</label>
                    <select id="filter-status" name="status">
                        <option value="">Semua status</option>
                        @foreach (\App\Models\BankQuestion::STATUSES as $status => $label)
                            <option value="{{ $status }}" @selected($filters['status'] === $status)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="button-group">
                <button class="button button-primary" type="submit">Terapkan filter</button>
                <a class="button button-quiet" href="{{ route('admin.quizzes.index') }}">Atur ulang</a>
            </div>
        </form>

        @forelse ($questions as $question)
            @php($keyIssues = $question->keyIssues())
            <article class="session-row">
                <div>
                    <strong>{{ \Illuminate\Support\Str::limit($question->prompt, 140) }}</strong>
                    <small>{{ $question->materialLabel() }} · {{ \App\Support\QuestionKey::label($question->type) }} · {{ $question->points }} poin · {{ $question->created_at?->format('d M Y') }} · dipakai di {{ $question->quiz_questions_count }} kuis{{ $keyIssues === [] ? '' : ' · kunci belum lengkap' }}{{ $question->explanation ? ' · ada pembahasan' : '' }}@if ($question->attachment_path) · file: <a class="text-link" href="{{ route('admin.question-bank.attachment', $question) }}" target="_blank" rel="noopener">{{ $question->attachment_name }}</a>@endif</small>
                </div>
                <span class="{{ $question->category === 'HOTS' ? 'active-badge' : 'status-badge' }}">{{ $question->category }}</span>
                <span class="{{ $question->status === 'available' && $keyIssues === [] ? 'status-badge' : 'draft-badge' }}">{{ \App\Models\BankQuestion::STATUSES[$question->status] ?? $question->status }}</span>
                <span class="control-buttons">
                    <a class="text-link" href="{{ route('admin.question-bank.show', $question) }}">Pratinjau</a>
                    <a class="text-link" href="{{ route('admin.question-bank.edit', $question) }}">Edit <span aria-hidden="true">&#8594;</span></a>
                </span>
            </article>
        @empty
            <div class="empty-state"><strong>{{ array_filter($filters) ? 'Tidak ada soal yang cocok dengan filter.' : 'Belum ada soal di bank soal.' }}</strong><span>Tambahkan soal secara manual, impor dari dokumen, atau buat draf dengan AI.</span></div>
        @endforelse

        @if ($questions->hasPages())
            <div class="button-group">
                @if ($questions->previousPageUrl())<a class="button button-quiet" href="{{ $questions->previousPageUrl() }}">&#8592; Sebelumnya</a>@endif
                <span class="section-count">HALAMAN {{ $questions->currentPage() }} / {{ $questions->lastPage() }}</span>
                @if ($questions->nextPageUrl())<a class="button button-quiet" href="{{ $questions->nextPageUrl() }}">Berikutnya &#8594;</a>@endif
            </div>
        @endif
    </section>

    <section class="content-section manage-lists">
        <div class="section-heading"><div><span class="section-kicker">KUIS TERSIMPAN</span><h2>Waktu &amp; batas percobaan</h2></div><span class="section-count">{{ $quizzes->count() }} KUIS</span></div>
        @forelse ($quizzes as $quiz)
            <article class="session-row">
                <div><strong>{{ $quiz->title }}</strong><small>{{ $quiz->subject?->name }} · {{ $quiz->questions_count }} soal · {{ (int) $quiz->questions_sum_points }} poin · {{ $quiz->attempts_count }} pengerjaan · {{ $quiz->is_published ? 'terbit' : 'draf' }} · <a class="text-link" href="{{ route('admin.quizzes.preview', $quiz) }}">Pratinjau</a></small></div>
                <form method="POST" action="{{ route('admin.quizzes.update', $quiz) }}" class="button-group">
                    @csrf
                    @method('PUT')
                    <label class="field-label" for="quiz-{{ $quiz->id }}-duration">Menit</label>
                    <input id="quiz-{{ $quiz->id }}-duration" name="duration_minutes" type="number" min="1" max="240" value="{{ $quiz->duration_minutes }}" required style="width: 72px">
                    <label class="field-label" for="quiz-{{ $quiz->id }}-attempts">Maks.</label>
                    <input id="quiz-{{ $quiz->id }}-attempts" name="max_attempts" type="number" min="1" max="20" value="{{ $quiz->max_attempts }}" placeholder="∞" style="width: 64px">
                    <label class="check-line"><input type="checkbox" name="is_published" value="1" @checked($quiz->is_published)> Terbit</label>
                    <button class="button button-quiet" type="submit">Simpan</button>
                </form>
            </article>
        @empty
            <div class="empty-state"><strong>Belum ada kuis.</strong><span>Klik "Buat kuis" untuk menyusun kuis dari bank soal.</span></div>
        @endforelse
    </section>
@endsection
