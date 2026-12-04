{{-- Tampilan soal seperti yang dilihat siswa, ditambah kunci & pembahasan untuk admin. --}}
@php
    $type = $item->type ?? 'mc';
    $options = \App\Support\QuestionKey::studentOptions($type, $item->choices, $seed ?? $item->id);
@endphp
<fieldset class="question-panel">
    <legend><span class="question-number">{{ str_pad($number, 2, '0', STR_PAD_LEFT) }}</span>{!! nl2br(e($item->prompt)) !!}</legend>
    <small class="optional">{{ \App\Support\QuestionKey::label($type) }} · {{ $item->category ?? 'LOTS' }} · {{ $item->points }} poin</small>
    @if ($type === 'matching')
        <div class="answer-options">
            @foreach ($options['left'] as $leftId => $left)
                <label class="answer-option"><span class="answer-key">{{ $loop->iteration }}</span><span>{{ $left }}</span>
                    <select disabled aria-label="Pasangan untuk {{ $left }}"><option>Pilih pasangan</option>@foreach ($options['right'] as $right)<option>{{ $right }}</option>@endforeach</select>
                </label>
            @endforeach
        </div>
    @else
        <div class="answer-options">
            @foreach ($options as $key => $choice)
                <label class="answer-option"><input type="radio" disabled><span class="answer-key">{{ $key }}</span><span>{{ $choice }}</span></label>
            @endforeach
        </div>
    @endif
    @if ($showKey ?? true)
        <small><strong>Kunci:</strong> {{ \App\Support\QuestionKey::describeKey($type, $item->choices, $item->correct_answer, $item->answer_key) }}</small>
        @if ($item->explanation)<small><strong>Pembahasan:</strong> {{ $item->explanation }}</small>@endif
    @endif
</fieldset>
