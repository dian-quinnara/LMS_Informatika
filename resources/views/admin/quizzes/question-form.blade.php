@extends('layouts.app')

@section('title', 'Edit soal')

@section('content')
    <section class="page-heading">
        <div><span class="section-kicker">BANK SOAL · {{ \App\Support\QuestionKey::label($question->type) }} · {{ $question->category }}</span><h1>Edit soal</h1><p>Perubahan hanya berlaku untuk kuis yang dibuat setelah ini; kuis lama memakai salinan soal sebelumnya.</p></div>
        <a class="button button-quiet" href="{{ route('admin.quizzes.index') }}">Kembali ke Soal &amp; Kuis</a>
    </section>

    <section class="form-panel">
        <div class="panel-heading"><span class="panel-index panel-index-blue">01</span><div><span class="section-kicker">BANK SOAL</span><h2>Edit soal</h2></div></div>
        <form method="POST" action="{{ route('admin.question-bank.update', $question) }}" class="form-stack" enctype="multipart/form-data">
            @csrf
            @method('PUT')
            @include('admin.quizzes.partials.question-fields')
            <button class="button button-primary" type="submit">Simpan perubahan</button>
        </form>
        <div class="button-group">
            <a class="button button-quiet" href="{{ route('admin.question-bank.show', $question) }}">Pratinjau</a>
            <form method="POST" action="{{ route('admin.question-bank.duplicate', $question) }}">
                @csrf
                <button class="button button-quiet" type="submit">Duplikat soal</button>
            </form>
            @if ($question->quiz_questions_count > 0)
                <small class="optional">Dipakai di {{ $question->quiz_questions_count }} kuis sehingga tidak dapat dihapus. Ubah status menjadi Draf agar tidak dipilih untuk kuis baru.</small>
            @else
                <form method="POST" action="{{ route('admin.question-bank.destroy', $question) }}" onsubmit="return confirm('Hapus soal ini dari bank soal? Tindakan ini tidak dapat dibatalkan.')">
                    @csrf
                    @method('DELETE')
                    <button class="button button-quiet" type="submit">Hapus dari bank soal</button>
                </form>
            @endif
        </div>
    </section>
@endsection
