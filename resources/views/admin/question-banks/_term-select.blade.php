<select name="semester_id" class="form-control @error('semester_id') is-invalid @enderror" required>
    <option value="">—</option>
    @foreach($terms as $term)
        <option value="{{ $term->id }}" @selected((string) $selected === (string) $term->id)>
            {{ $term->name }} — {{ $term->academicYear?->name }}
        </option>
    @endforeach
</select>
@error('semester_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
