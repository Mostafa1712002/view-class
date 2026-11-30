<div class="card mb-3" @if($isStatus ?? false) data-report-status role="status" @endif>
    <div class="card-body ds-empty">
        <div class="ds-empty-icon"><x-svg-icon :name="$icon" :size="32" /></div>
        <div class="ds-empty-title" @if($isStatus ?? false) data-status-title @endif>{{ $title }}</div>
        @isset($description)
            <div class="ds-empty-desc" @if($isStatus ?? false) data-status-description @endif>{{ $description }}</div>
        @endisset
    </div>
</div>
