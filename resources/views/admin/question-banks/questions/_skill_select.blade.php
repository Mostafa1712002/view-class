@php
    $fixedWeeks = \App\Support\FixedTermWeek::enabled();
    $showSkill = $fixedWeeks || $weeks->contains('id', $selectedWeek);
    $matchingSkills = $fixedWeeks
        ? $skills->filter(fn ($item) => $item->{$weekField} === null || (string) $item->{$weekField} === (string) $selectedWeek)
        : $skills->where('week_id', $selectedWeek);
@endphp
<div class="{{ $columnClass }}">
    <label class="form-label" for="{{ $skillId }}">{{ $label }}</label>
    <select name="skill_id" id="{{ $skillId }}" class="custom-select {{ $selectClass }}"
            data-skills='@json($skills)' @disabled(! $showSkill)>
        <option value="">{{ $showSkill ? $placeholder : 'اختر الأسبوع أولاً' }}</option>
        @if($showSkill)
            @foreach($matchingSkills as $item)
                <option value="{{ $item->id }}" @selected((string) $selectedSkill === (string) $item->id)>{{ $item->name }}</option>
            @endforeach
        @endif
    </select>
    @error('skill_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
</div>
<script>
(function () {
    var week = document.getElementById(@json($weekId));
    var skill = document.getElementById(@json($skillId));
    var skills = JSON.parse(skill.dataset.skills);
    var fixedWeeks = @json($fixedWeeks);
    var weekField = @json($weekField);

    week.addEventListener('change', function () {
        var selected = skill.value;
        skill.replaceChildren();
        skill.disabled = !fixedWeeks && !week.value;
        skill.add(new Option(skill.disabled ? 'اختر الأسبوع أولاً' : @json($placeholder), ''));
        if (skill.disabled) return;

        skills.forEach(function (item) {
            if (String(item[weekField]) === week.value || (fixedWeeks && item[weekField] === null)) {
                skill.add(new Option(item.name, item.id, false, String(item.id) === selected));
            }
        });
    });
})();
</script>
