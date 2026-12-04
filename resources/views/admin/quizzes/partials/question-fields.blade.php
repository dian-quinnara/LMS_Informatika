@php
    $question ??= null;
    $values ??= [];
    $withAttachment ??= true;
    $withStatus ??= true;
    $currentType = old('type', $values['type'] ?? 'mc');
@endphp
<label class="field-label" for="bank-material">Topik / materi</label>
<select id="bank-material" name="material" required>
    <option value="">Pilih materi yang ada</option>
    @foreach ($materialOptions as $group => $options)
        <optgroup label="{{ $group }}">
            @foreach ($options as $value => $label)
                <option value="{{ $value }}" @selected(old('material', $values['material'] ?? null) === $value)>{{ $label }}</option>
            @endforeach
        </optgroup>
    @endforeach
</select>
<div class="form-inline">
    <div>
        <label class="field-label" for="bank-type">Tipe soal</label>
        <select id="bank-type" name="type" data-question-type>
            @foreach (\App\Support\QuestionKey::TYPES as $type => $typeLabel)
                <option value="{{ $type }}" @selected($currentType === $type)>{{ $typeLabel }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="field-label" for="bank-category">Kategori</label>
        <select id="bank-category" name="category" required>
            @foreach (\App\Models\BankQuestion::CATEGORIES as $category)
                <option value="{{ $category }}" @selected(old('category', $values['category'] ?? null) === $category)>{{ $category }}{{ $category === 'LOTS' ? ' · berpikir tingkat rendah' : ' · berpikir tingkat tinggi' }}</option>
            @endforeach
        </select>
    </div>
    <div>
        <label class="field-label" for="bank-points">Poin</label>
        <input id="bank-points" name="points" type="number" min="1" max="100" value="{{ old('points', $values['points'] ?? 1) }}" required>
    </div>
</div>
<label class="field-label" for="bank-prompt">Pertanyaan / pernyataan</label>
<textarea id="bank-prompt" name="prompt" rows="3" required maxlength="2000" placeholder="Tulis pertanyaan, pernyataan benar/salah, atau instruksi menjodohkan">{{ old('prompt', $values['prompt'] ?? '') }}</textarea>
@if ($withAttachment)
    <label class="field-label" for="bank-attachment">File soal: PDF, Word, atau gambar <span class="optional">OPSIONAL · MAKS. 10 MB</span></label>
    <input id="bank-attachment" name="attachment" type="file" accept=".pdf,.doc,.docx,.jpg,.jpeg,.png,.gif,.webp,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,image/*">
    @if ($question?->attachment_path)
        <small class="optional">File saat ini: <a class="text-link" href="{{ route('admin.question-bank.attachment', $question) }}" target="_blank" rel="noopener">{{ $question->attachment_name }}</a>. Unggah file baru untuk mengganti.</small>
        <label class="check-line"><input type="checkbox" name="remove_attachment" value="1"> Hapus file soal</label>
    @endif
@endif

<div class="form-stack" data-type-section="mc" @if ($currentType !== 'mc') hidden @endif>
    <span class="field-label">Pilihan jawaban <span class="optional">MIN. 2 · ISI BERURUTAN · KOSONGKAN SISANYA</span></span>
    <div class="choice-grid">
        @foreach (\App\Support\QuestionKey::MC_KEYS as $choice)
            <div><label class="field-label" for="bank-choice-{{ strtolower($choice) }}">Pilihan {{ $choice }}</label><input id="bank-choice-{{ strtolower($choice) }}" name="choices[{{ $choice }}]" value="{{ old('choices.'.$choice, $values['choices'][$choice] ?? '') }}" maxlength="255"></div>
        @endforeach
    </div>
    <label class="field-label" for="bank-answer">Kunci jawaban</label>
    <select id="bank-answer" name="correct_answer">
        <option value="">Pilih kunci</option>
        @foreach (\App\Support\QuestionKey::MC_KEYS as $choice)
            <option value="{{ $choice }}" @selected(old('correct_answer', $values['correct_answer'] ?? null) === $choice)>{{ $choice }}</option>
        @endforeach
    </select>
</div>

<div class="form-stack" data-type-section="tf" @if ($currentType !== 'tf') hidden @endif>
    <label class="field-label" for="bank-tf-answer">Kunci jawaban</label>
    <select id="bank-tf-answer" name="tf_answer">
        <option value="">Pilih Benar atau Salah</option>
        @foreach (\App\Support\QuestionKey::TF_CHOICES as $value => $label)
            <option value="{{ $value }}" @selected(old('tf_answer', $values['tf_answer'] ?? null) === $value)>{{ $label }}</option>
        @endforeach
    </select>
</div>

<div class="form-stack" data-type-section="matching" @if ($currentType !== 'matching') hidden @endif>
    <span class="field-label">Pasangan yang benar <span class="optional">{{ \App\Support\QuestionKey::MIN_PAIRS }}–{{ \App\Support\QuestionKey::MAX_PAIRS }} PASANGAN · KOLOM B DIACAK UNTUK SISWA</span></span>
    @for ($i = 0; $i < \App\Support\QuestionKey::MAX_PAIRS; $i++)
        <div class="choice-grid">
            <div><label class="field-label" for="bank-pair-{{ $i }}-left">Kolom A · {{ $i + 1 }}</label><input id="bank-pair-{{ $i }}-left" name="pairs[{{ $i }}][left]" value="{{ old('pairs.'.$i.'.left', $values['pairs'][$i]['left'] ?? '') }}" maxlength="255" placeholder="{{ $i === 0 ? 'Istilah / konsep' : '' }}"></div>
            <div><label class="field-label" for="bank-pair-{{ $i }}-right">Kolom B · {{ $i + 1 }}</label><input id="bank-pair-{{ $i }}-right" name="pairs[{{ $i }}][right]" value="{{ old('pairs.'.$i.'.right', $values['pairs'][$i]['right'] ?? '') }}" maxlength="255" placeholder="{{ $i === 0 ? 'Definisi / pasangan yang benar' : '' }}"></div>
        </div>
    @endfor
</div>

<label class="field-label" for="bank-explanation">Pembahasan <span class="optional">OPSIONAL</span></label>
<textarea id="bank-explanation" name="explanation" rows="3" maxlength="3000" placeholder="Jelaskan mengapa jawaban tersebut benar">{{ old('explanation', $values['explanation'] ?? '') }}</textarea>
@if ($withStatus)
    <label class="field-label" for="bank-status">Status</label>
    <select id="bank-status" name="status">
        @foreach (\App\Models\BankQuestion::STATUSES as $status => $statusLabel)
            <option value="{{ $status }}" @selected(old('status', $values['status'] ?? 'available') === $status)>{{ $statusLabel }}{{ $status === 'draft' ? ' · belum dapat dipakai di kuis' : ' · dapat dipilih untuk kuis' }}</option>
        @endforeach
    </select>
@endif
@once
    <script src="{{ asset('js/question-editor.js') }}" defer></script>
@endonce
