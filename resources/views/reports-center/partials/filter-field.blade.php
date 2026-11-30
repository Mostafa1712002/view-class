@php
    $label = __('reports_center.'.($field['label'] ?? $key));
    $items = $field['options'] ?? $options[$key] ?? [];
    $id = 'rc-filter-'.$key;
    $today = today()->toDateString();
@endphp
@switch($field['kind'])
    @case('period')
        <fieldset class="rc-field">
            <legend>{{ $label }}</legend>
            <div class="rc-segments">
                @foreach(['daily', 'weekly', 'monthly', 'custom'] as $period)
                    <label><input type="radio" name="period" value="{{ $period }}" @checked($period === 'daily')><span>{{ __('reports_center.'.$period) }}</span></label>
                @endforeach
            </div>
        </fieldset>
        @foreach(['date', 'from', 'to'] as $part)
            <div class="rc-field" data-period-date="{{ $part }}" @if($part !== 'date') hidden @endif>
                <label for="rc-filter-{{ $part }}">{{ __('reports_center.'.$part) }}</label>
                <input id="rc-filter-{{ $part }}" class="form-control" type="date" name="{{ $part }}" value="{{ $today }}" required @disabled($part !== 'date')>
            </div>
        @endforeach
        @break
    @case('date')
        <div class="rc-field">
            <label for="{{ $id }}">{{ $label }}</label>
            <input id="{{ $id }}" class="form-control" type="date" name="{{ $key }}" value="{{ $today }}" required>
        </div>
        @break
    @case('segments')
        <fieldset class="rc-field">
            <legend>{{ $label }}</legend>
            <div class="rc-segments">
                @foreach($items as $item)
                    <label><input type="radio" name="{{ $key }}" value="{{ $item['value'] }}" @checked($item['value'] === ($field['default'] ?? $items[0]['value']))><span>{{ $item['label'] }}</span></label>
                @endforeach
            </div>
        </fieldset>
        @break
    @case('select')
        <div class="rc-field rc-field-grow">
            <label for="{{ $id }}">{{ $label }}</label>
            <select id="{{ $id }}" class="form-control" name="{{ $key }}{{ ($field['single'] ?? false) && $key === 'school_ids' ? '[]' : '' }}" @required($field['single'] ?? false) data-depends="{{ $field['depends'] ?? '' }}">
                @if(isset($field['all']))<option value="">{{ __('reports_center.'.$field['all']) }}</option>@endif
                @foreach($items as $item)
                    <option value="{{ $item['value'] }}" data-parent="{{ $item['parent'] ?? '' }}">{{ $item['label'] }}</option>
                @endforeach
            </select>
        </div>
        @break
    @case('checklist')
    @case('radios')
        @if(count($items) > 1)
            <fieldset class="rc-field rc-school-options" @unless($field['disclosure'] ?? false) data-except='@json($field["except"] ?? [])' @endunless>
                <legend>{{ $label }}</legend>
                @if($field['kind'] === 'checklist')
                    <label><input type="checkbox" data-check-all checked> @lang('reports_center.select_all')</label>
                @endif
                <div class="rc-school-list">
                    @foreach($items as $item)
                        <label>
                            <input type="{{ $field['kind'] === 'checklist' ? 'checkbox' : 'radio' }}" name="{{ $key }}[]" value="{{ $item['value'] }}"
                                @checked($field['kind'] === 'checklist' || ($loop->first && !($field['optional'] ?? false)))> {{ $item['label'] }}
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endif
        @break
    @case('checkbox')
        <label class="rc-check"><input type="checkbox" name="{{ $key }}" value="1"> {{ $label }}</label>
        @break
    @case('search')
        <div class="rc-field rc-field-grow">
            <label for="{{ $id }}">{{ $label }}</label>
            <input id="{{ $id }}" class="form-control" type="search" name="{{ $key }}" maxlength="255">
        </div>
        @break
@endswitch
