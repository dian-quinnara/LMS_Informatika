@extends('layouts.app')

@section('title', 'Buat kuis')

@section('content')
    <section class="page-heading">
        <div><span class="section-kicker">SUSUN KUIS</span><h1>Buat kuis dari bank soal</h1><p>Pilih soal berstatus tersedia dengan kunci lengkap. Tipe soal boleh dicampur. Kuis disimpan sebagai draf kecuali Anda langsung menerbitkannya; pratinjau tampil setelah disimpan.</p></div>
        <a class="button button-quiet" href="{{ route('admin.quizzes.index') }}">Kembali ke Soal &amp; Kuis</a>
    </section>

    <form method="GET" action="{{ route('admin.quizzes.create') }}" class="form-panel form-stack">
        <div class="form-inline">
            <div>
                <label class="field-label" for="builder-material">Saring materi</label>
                <select id="builder-material" name="material">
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
                <label class="field-label" for="builder-type">Tipe</label>
                <select id="builder-type" name="type">
                    <option value="">Semua tipe</option>
                    @foreach (\App\Support\QuestionKey::TYPES as $type => $label)
                        <option value="{{ $type }}" @selected($filters['type'] === $type)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="field-label" for="builder-category">Kategori</label>
                <select id="builder-category" name="category">
                    <option value="">LOTS &amp; HOTS</option>
                    @foreach (\App\Models\BankQuestion::CATEGORIES as $category)
                        <option value="{{ $category }}" @selected($filters['category'] === $category)>{{ $category }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        <div class="button-group"><button class="button button-quiet" type="submit">Saring soal</button></div>
    </form>

    <section class="form-panel">
        <div class="panel-heading"><span class="panel-index panel-index-yellow">02</span><div><span class="section-kicker">SUSUN KUIS</span><h2>Data kuis &amp; soal</h2></div></div>
        <form method="POST" action="{{ route('admin.quizzes.store') }}" class="form-stack" data-quiz-builder data-single-submit>
            @csrf
            <label class="field-label" for="quiz-subject">Topik</label>
            <select id="quiz-subject" name="subject_id" required><option value="">Pilih topik</option>@foreach ($subjects as $subject)<option value="{{ $subject->id }}" @selected((int) old('subject_id') === $subject->id)>{{ $subject->name }}</option>@endforeach</select>
            <label class="field-label" for="quiz-title">Judul kuis</label>
            <input id="quiz-title" name="title" value="{{ old('title') }}" maxlength="255" placeholder="Kuis Searching" required>
            <label class="field-label" for="quiz-description">Deskripsi <span class="optional">OPSIONAL</span></label>
            <textarea id="quiz-description" name="description" rows="2" maxlength="2000">{{ old('description') }}</textarea>
            <div class="form-inline">
                <div><label class="field-label" for="quiz-duration">Waktu (menit)</label><input id="quiz-duration" name="duration_minutes" type="number" min="1" max="240" value="{{ old('duration_minutes', 20) }}" required></div>
                <div><label class="field-label" for="quiz-attempts">Batas percobaan <span class="optional">KOSONG = TANPA BATAS</span></label><input id="quiz-attempts" name="max_attempts" type="number" min="1" max="20" value="{{ old('max_attempts', 1) }}"></div>
            </div>
            <div class="section-heading"><div><span class="field-label">Pilih soal ({{ $questions->count() }} tersedia)</span></div><span class="section-count" data-quiz-total>0 SOAL · 0 POIN</span></div>
            @forelse ($questions as $question)
                <label class="check-line"><input type="checkbox" name="question_ids[]" value="{{ $question->id }}" data-points="{{ $question->points }}" @checked(in_array($question->id, old('question_ids', [])))> [{{ $question->category }} · {{ \App\Support\QuestionKey::label($question->type) }} · {{ $question->points }} poin] {{ \Illuminate\Support\Str::limit($question->prompt, 90) }} · {{ $question->materialLabel() }}</label>
            @empty
                <div class="empty-state"><strong>Belum ada soal yang siap dipakai.</strong><span>Tambahkan soal atau ubah status draf menjadi tersedia di bank soal.</span></div>
            @endforelse
            <label class="check-line"><input type="checkbox" name="is_published" value="1" @checked(old('is_published'))> Langsung terbitkan untuk siswa (biarkan kosong untuk menyimpan sebagai draf)</label>
            <button class="button button-primary" type="submit" @disabled($questions->isEmpty() || $subjects->isEmpty())>Simpan kuis &amp; lihat pratinjau</button>
        </form>
    </section>
    <script src="{{ asset('js/question-editor.js') }}" defer></script>
@endsection
