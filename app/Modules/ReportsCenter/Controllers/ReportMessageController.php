<?php

namespace App\Modules\ReportsCenter\Controllers;

use App\Modules\ReportsCenter\Actions\PrepareAttendanceMessage;
use App\Modules\ReportsCenter\Actions\PrepareTeacherReminders;
use App\Modules\ReportsCenter\Actions\SendAttendanceMessages;
use App\Modules\ReportsCenter\Actions\SendTeacherReminders;
use App\Modules\ReportsCenter\Reports\Students\AbsenceReport;
use App\Modules\ReportsCenter\Repositories\Contracts\ScopeRepository;
use App\Modules\ReportsCenter\Support\ReportFilters;
use App\Modules\ReportsCenter\Support\ReportScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ReportMessageController
{
    public function __construct(
        private ReportScope $scope,
        private ScopeRepository $schools,
        private AbsenceReport $report,
    ) {}

    public function preview(Request $request, PrepareAttendanceMessage $prepare, PrepareTeacherReminders $reminders): JsonResponse
    {
        [$filters, $data] = $this->input($request);
        $reminder = $data['kind'] === 'reminder';
        $messages = $reminder ? $reminders->execute($filters, $data['ids']) : $prepare->execute($filters, $data);
        // Students whose parents opted out (or have no linked parent) get no message; list them instead of dropping silently.
        $skipped = $reminder ? collect() : $messages->filter(fn (array $m) => $m['recipients'] === [])->pluck('preview.student');
        if (! $reminder) {
            $messages = $messages->filter(fn (array $m) => $m['recipients'] !== [])->values();
        }

        return response()->json([
            'count' => $messages->count(),
            'skipped' => $skipped->values(),
            'subject' => $data['subject'],
            'body' => $data['body'],
            'messages' => $reminder ? $messages : $messages->pluck('preview'),
        ]);
    }

    public function send(Request $request, SendAttendanceMessages $send, SendTeacherReminders $reminders): JsonResponse
    {
        [$filters, $data] = $this->input($request, true);

        $action = $data['kind'] === 'reminder' ? $reminders : $send;

        return response()->json(['sent' => $action->execute($request->user()->id, $filters, $data)]);
    }

    private function input(Request $request, bool $sending = false): array
    {
        $this->scope->authorize();
        $reminder = $request->input('kind') === 'reminder';
        $data = $request->validate([
            'kind' => 'required|in:absence,presence,late,reminder',
            'selection' => $reminder ? 'required|in:teachers' : 'required|in:students,records',
            'ids' => 'required|array|min:1|max:'.ReportFilters::LIMIT,
            'ids.*' => 'required|integer|min:1|distinct',
            'audiences' => 'required|array|min:1|max:2',
            'audiences.*' => $reminder ? 'required|in:teachers|distinct' : 'required|in:parents,students|distinct',
            'filters' => 'present|array',
            'subject' => ($sending ? 'required' : 'sometimes').'|string|max:255',
            'body' => ($sending ? 'required' : 'sometimes').'|string|max:10000',
        ]);
        $schools = $this->scope->allowedSchools();
        if ($reminder) {
            $data['filters']['school_ids'] ??= array_slice(array_keys($schools), 0, 1);
        }
        $filters = ReportFilters::resolve($data['filters'], $schools, $this->schools->calendars(array_keys($schools)),
            $reminder ? [] : $this->report->rules() + ['student_id' => 'nullable|integer|min:1'], $reminder);
        $kind = $data['kind'];
        $prefix = $kind === 'absence' ? 'default' : "default_$kind";

        return [$filters, $data + [
            'subject' => __("reports_center.{$prefix}_subject", [], 'ar'),
            'body' => __("reports_center.{$prefix}_body", [], 'ar'),
        ]];
    }
}
