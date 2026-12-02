@extends('layouts.admin')

@section('title', 'تقويم الحضور')

@section('content')
<div class="container-fluid">
    <h1 class="h3 mb-3">تقويم الحضور</h1>

    <form method="GET" class="card card-body mb-3">
        <div class="form-row align-items-end">
            <div class="form-group col-md-5">
                <label for="class_id">@lang('common.classroom')</label>
                <select class="form-control" name="class_id" id="class_id" required>
                    <option value="">اختر الفصل</option>
                    @foreach($classes as $class)
                        <option value="{{ $class->id }}" @selected(request('class_id') == $class->id)>{{ $class->full_name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group col-md-4">
                <label for="month">الشهر</label>
                <input class="form-control" type="month" name="month" id="month" value="{{ $month }}">
                @error('month') <div class="text-danger">{{ $message }}</div> @enderror
            </div>
            <div class="form-group col-md-3">
                <button type="submit" class="btn btn-primary">عرض التقويم</button>
            </div>
        </div>
    </form>

    @if($calendar)
        @php
            $start = $calendar['start_of_month'];
            $end = $calendar['end_of_month'];
            $weeks = collect(range(1 - $start->dayOfWeek, $end->day))->chunk(7);
        @endphp
        <div class="card">
            <div class="card-body table-responsive">
                <table class="table table-bordered">
                    <caption class="sr-only">{{ $calendar['class']->full_name }} — {{ $calendar['month'] }}</caption>
                    <thead>
                        <tr>
                            @foreach(\App\Models\SchedulePeriod::DAYS as $dayName)
                                <th scope="col">{{ $dayName }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($weeks as $week)
                            <tr>
                                @foreach($week->pad(7, null) as $day)
                                    <td>
                                        @if($day > 0)
                                            <strong>{{ $day }}</strong>
                                            @php($counts = $calendar['attendances']->get($start->copy()->day($day)->toDateString(), collect())->countBy('status'))
                                            @foreach($counts as $status => $count)
                                                <div>{{ \App\Models\Attendance::STATUSES[$status] ?? $status }}: {{ $count }}</div>
                                            @endforeach
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
@endsection
