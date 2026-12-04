@extends('layouts.app')

@section('title', 'Mengerjakan simulasi')

@section('content')
    <section class="page-heading">
        <div><span class="section-kicker">{{ $attempt->simulation->subject->name }} · {{ $attempt->simulation->duration_minutes }} MENIT</span><h1>{{ $attempt->simulation->title }}</h1><p>Pilih satu jawaban untuk setiap pertanyaan.</p></div>
        <span class="role-pill">{{ $attempt->simulation->questions->count() }} SOAL</span>
    </section>
    <form method="POST" action="{{ route('attempts.submit', $attempt) }}" class="question-stack">
        @csrf
        @foreach ($attempt->simulation->questions as $question)
            <fieldset class="question-panel">
                <legend><span class="question-number">{{ str_pad($loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>{!! nl2br(e($question->prompt)) !!}</legend>
                @if ($question->attachment_path)
                    @if (\App\Support\StoredAttachment::isImage($question->attachment_mime))
                        <img src="{{ route('questions.attachment', $question) }}" alt="Gambar soal {{ $loop->iteration }}" loading="lazy" style="max-width: 100%; height: auto; border-radius: 8px;">
                    @else
                        <a class="text-link" href="{{ route('questions.attachment', $question) }}" target="_blank" rel="noopener">Buka file soal: {{ $question->attachment_name }} <span aria-hidden="true">&#8594;</span></a>
                    @endif
                @endif
                @php
                    $options = \App\Support\QuestionKey::studentOptions($question->type, $question->choices, $attempt->id.'-'.$question->id);
                @endphp
                <div class="answer-options">
                    @if ($question->type === 'matching')
                        {{-- Kolom B diacak per percobaan; pasangan benar tidak dikirim ke browser. --}}
                        @foreach ($options['left'] as $leftId => $left)
                            <label class="answer-option" for="answer-{{ $question->id }}-{{ $leftId }}"><span class="answer-key">{{ $loop->iteration }}</span><span>{{ $left }}</span>
                                <select id="answer-{{ $question->id }}-{{ $leftId }}" name="answers[{{ $question->id }}][{{ $leftId }}]">
                                    <option value="">Pilih pasangan</option>
                                    @foreach ($options['right'] as $rightId => $right)
                                        <option value="{{ $rightId }}" @selected(old('answers.'.$question->id.'.'.$leftId) === $rightId)>{{ $right }}</option>
                                    @endforeach
                                </select>
                            </label>
                        @endforeach
                    @else
                        @foreach ($options as $key => $choice)
                            <label class="answer-option"><input type="radio" name="answers[{{ $question->id }}]" value="{{ $key }}" @checked(old('answers.'.$question->id) === $key)><span class="answer-key">{{ $key }}</span><span>{{ $choice }}</span></label>
                        @endforeach
                    @endif
                </div>
            </fieldset>
        @endforeach
        <button class="button button-primary" type="submit">Kirim jawaban <span aria-hidden="true">&#8594;</span></button>
    </form>
@endsection