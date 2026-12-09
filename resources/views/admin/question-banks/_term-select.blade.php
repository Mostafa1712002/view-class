@if(\App\Support\FixedTermWeek::enabled())
    @php
        $currentTerm = isset($bank) && $bank->exists ? $bank->term_number : null;
        $selected = ($plusLocked ?? false) ? $currentTerm : old('term_number', $currentTerm);
        if ($currentTerm === 3) {
            $terms[3] = \App\Support\FixedTermWeek::termLabel(3);
        }
    @endphp
    <select name="term_number" class="form-control @error('term_number') is-invalid @enderror" required @disabled($plusLocked ?? false)>
        <option value="">—</option>
        @foreach($terms as $number => $label)
            <option value="{{ $number }}" @selected((string) $selected === (string) $number)>{{ $label }}</option>
        @endforeach
    </select>
    @error('term_number')<div class="invalid-feedback">{{ $message }}</div>@enderror
@else
<select name="semester_id" class="form-control @error('semester_id') is-invalid @enderror" required @disabled($plusLocked ?? false)>
    <option value="">—</option>
    @foreach($terms as $term)
        <option value="{{ $term->id }}" @selected((string) $selected === (string) $term->id)>
            {{ $term->name }} — {{ $term->academicYear?->name }}
        </option>
    @endforeach
</select>
@error('semester_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
@endif
