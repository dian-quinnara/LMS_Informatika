<label class="field-label" for="{{ $id }}">Topik / materi</label>
<select id="{{ $id }}" name="{{ $name }}" required>
    <option value="">Pilih materi yang ada</option>
    @foreach ($materialOptions as $group => $options)
        <optgroup label="{{ $group }}">
            @foreach ($options as $value => $label)
                <option value="{{ $value }}" @selected(old($name) === $value)>{{ $label }}</option>
            @endforeach
        </optgroup>
    @endforeach
</select>
