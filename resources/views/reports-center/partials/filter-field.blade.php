@php
    $label = __('reports_center.'.($field['label'] ?? $key));
    $items = $field['options'] ?? $options[$key] ?? [];
    $id = 'rc-filter-'.$key;
    $today = today()->toDateString();
    $col = 'col-12 col-sm-6 col-lg-4 col-xl-3 mb-2';
@endphp
@switch($field['kind'])
    @case('period')
        <fieldset class="col-12 col-md-auto mb-2 rc-segment-field">
            <legend>{{ $label }}</legend>
            <div class="btn-group-toggle rc-segments rc-period-options">
                @foreach(['daily', 'weekly', 'monthly', 'custom'] as $period)
                    <label class="btn btn-outline-secondary {{ $period === 'daily' ? 'active' : '' }}">
                        <input type="radio" name="period" value="{{ $period }}" @checked($period === 'daily')>
                        <span>{{ __('reports_center.'.$period) }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>
        @foreach(['date', 'from', 'to'] as $part)
            <div class="col-12 col-sm-6 col-lg mb-2 rc-date-col" data-period-date="{{ $part }}" @if($part !== 'date') hidden @endif>
                <label for="rc-filter-{{ $part }}">{{ __('reports_center.'.$part) }}</label>
                <input id="rc-filter-{{ $part }}" class="form-control" type="date" name="{{ $part }}" value="{{ $today }}" required @disabled($part !== 'date')>
            </div>
        @endforeach
        @break
    @case('date')
        <div class="{{ $col }}">
            <label for="{{ $id }}">{{ $label }}</label>
            <input id="{{ $id }}" class="form-control" type="date" name="{{ $key }}" value="{{ $today }}" required>
        </div>
        @break
    @case('segments')
        <fieldset class="col-12 col-md-auto mb-2 rc-segment-field">
            <legend>{{ $label }}</legend>
            <div class="btn-group-toggle rc-segments">
                @foreach($items as $item)
                    @php($active = $item['value'] === ($field['default'] ?? $items[0]['value']))
                    <label class="btn btn-outline-secondary {{ $active ? 'active' : '' }}">
                        <input type="radio" name="{{ $key }}" value="{{ $item['value'] }}" @checked($active)>
                        <span>{{ $item['label'] }}</span>
                    </label>
                @endforeach
            </div>
        </fieldset>
        @break
    @case('select')
        <div class="{{ $key === 'school_ids' ? 'col-12 col-md-6 col-xl-4 mb-2' : $col }}">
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
            <fieldset class="col-12 mb-2 rc-school-options" @unless($field['disclosure'] ?? false) data-except='@json($field["except"] ?? [])' @endunless>
                <legend>{{ $label }}</legend>
                @if($field['kind'] === 'checklist')
                    <label class="d-inline-flex align-items-center rc-gap"><input type="checkbox" data-check-all checked> @lang('reports_center.select_all')</label>
                @endif
                <div class="rc-school-list d-flex flex-wrap rc-gap">
                    @foreach($items as $item)
                        <label class="d-inline-flex align-items-center rc-gap mb-0">
                            <input type="{{ $field['kind'] === 'checklist' ? 'checkbox' : 'radio' }}" name="{{ $key }}[]" value="{{ $item['value'] }}"
                                @checked($field['kind'] === 'checklist' || ($loop->first && !($field['optional'] ?? false)))> {{ $item['label'] }}
                        </label>
                    @endforeach
                </div>
            </fieldset>
        @endif
        @break
    @case('checkbox')
        <div class="col-12 mb-2">
            <label class="d-inline-flex align-items-center rc-gap mb-0"><input type="checkbox" name="{{ $key }}" value="1"> {{ $label }}</label>
        </div>
        @break
    @case('search')
        <div class="{{ $col }}">
            <label for="{{ $id }}">{{ $label }}</label>
            <input id="{{ $id }}" class="form-control" type="search" name="{{ $key }}" maxlength="255">
        </div>
        @break
@endswitch
