<div class="ex-item">
    <div class="ex-item-head fw-bold">{{ $item['name'] }}
        @if (isset($itemParts[$item['id']]))
            <span class="small text-muted">@lang('evaluation.split.assignee', ['name' => $itemParts[$item['id']]['name']])</span>
            <span class="badge bg-info">@lang('evaluation.split.status.'.$itemParts[$item['id']]['status'])</span>
        @endif
        @if ($type !== 'checklist')<span class="badge bg-secondary">{{ $item['weight'] }}%</span>@endif
    </div>
    <div class="ex-item-body">
        @if ($type === 'rubric' && !isset($indicatorWeights[$item['id']]))
            @php $chosen = $responses['items'][$item['id']] ?? null; @endphp
            @foreach ($levels as $lvl)
                <div>@if($chosen===$lvl['id'])<i class="la la-check-circle text-success"></i>@else<i class="la la-circle text-muted"></i>@endif {{ $lvl['label'] }}</div>
            @endforeach
        @elseif ($type === 'percentage')
            @php
                $entered = $responses['items'][$item['id']] ?? null;
                $calc    = $entered !== null ? round((float) $entered * (float) $item['weight'] / 100, 2) : 0;
            @endphp
            <div>
                @lang('evaluation.execute.fields.entered_percentage'):
                <strong>{{ $entered !== null ? rtrim(rtrim(number_format((float) $entered, 2), '0'), '.') . '%' : '—' }}</strong>
                <span class="text-muted small">(@lang('evaluation.execute.fields.weight'): {{ $item['weight'] }}% — @lang('evaluation.execute.fields.calculated'): {{ $calc }}%)</span>
            </div>
        @else
            @foreach (($item['indicators'] ?? []) as $ind)
                @if (($ind['status'] ?? 'active') === 'disabled') @continue @endif
                @php $ans = $responses['indicators'][$ind['id']] ?? null; @endphp
                <div class="mb-1">{{ $ind['text'] }} —
                    @if ($type === 'checklist')
                        @if($ans===true)<span class="text-success">@lang('evaluation.execute.fields.met')</span>@elseif($ans===false)<span class="text-danger">@lang('evaluation.execute.fields.not_met')</span>@else<span class="text-muted">—</span>@endif
                    @else
                        <strong>{{ $levels->firstWhere('id', $ans)['label'] ?? '—' }}</strong>
                    @endif
                </div>
            @endforeach
        @endif
        @if (isset($partProgress, $responses['notes'][$item['id']]))
            <p class="text-muted small mb-0">{{ $responses['notes'][$item['id']] }}</p>
        @endif
    </div>
</div>
