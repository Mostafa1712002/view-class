@php
    $showSkill = $weeks->contains('id', $selectedWeek);
@endphp
<div class="{{ $columnClass }}" @if(! $showSkill) hidden @endif>
    <label class="form-label" for="{{ $skillId }}">{{ $label }}</label>
    <select name="skill_id" id="{{ $skillId }}" class="custom-select {{ $selectClass }}"
            data-skills='@json($skills)' @disabled(! $showSkill)>
        @if($showSkill)
            <option value="">{{ $placeholder }}</option>
            @foreach($skills->where('week_id', $selectedWeek) as $item)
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

    week.addEventListener('change', function () {
        var selected = skill.value;
        skill.replaceChildren();
        skill.disabled = skill.parentElement.hidden = !week.value;
        if (!week.value) return;

        skill.add(new Option(@json($placeholder), ''));
        skills.forEach(function (item) {
            if (String(item.week_id) === week.value) {
                skill.add(new Option(item.name, item.id, false, String(item.id) === selected));
            }
        });
    });
})();
</script>
