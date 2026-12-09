@php
    $currentTerm = $exam->term_number ?? null;
    $selected = old('term_number', $currentTerm);
    if ($currentTerm === 3) {
        $terms[3] = $exam->termLabel();
    }
@endphp
<select name="term_number" class="form-select @error('term_number') is-invalid @enderror" required>
    <option value="">اختر الفصل</option>
    @foreach($terms as $number => $label)
        <option value="{{ $number }}" @selected((string) $selected === (string) $number)>{{ $label }}</option>
    @endforeach
</select>
@error('term_number')
    <div class="invalid-feedback">{{ $message }}</div>
@enderror
