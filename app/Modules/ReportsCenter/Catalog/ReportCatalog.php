<?php

namespace App\Modules\ReportsCenter\Catalog;

use App\Modules\ReportsCenter\Reports\Students\AbsenceListReport;
use App\Modules\ReportsCenter\Reports\Students\AbsenceReport;
use App\Modules\ReportsCenter\Reports\Students\AggregateReport;
use App\Modules\ReportsCenter\Reports\Students\AttendanceStatusReport;
use App\Modules\ReportsCenter\Reports\Students\BehaviorReport;
use App\Modules\ReportsCenter\Reports\Students\LateReport;
use App\Modules\ReportsCenter\Reports\Students\LoginsReport;
use App\Modules\ReportsCenter\Reports\Students\PerformanceReport;
use App\Modules\ReportsCenter\Reports\Students\PointsReport;
use App\Modules\ReportsCenter\Reports\Students\PresenceReport;
use App\Modules\ReportsCenter\Reports\Teachers;

final class ReportCatalog
{
    private const GROUPS = [
        'students' => [
            'student-attendance' => [
                'absence' => ['person-x', AbsenceReport::class],
                'presence' => ['person-check', PresenceReport::class],
                'aggregate' => ['bar-chart', AggregateReport::class],
                'absence-list' => ['list-ul', AbsenceListReport::class],
                'late' => ['clock', LateReport::class],
                'status' => ['activity', AttendanceStatusReport::class],
            ],
            'behavior' => ['behavior' => ['flag-fill', BehaviorReport::class], 'points' => ['star-fill', PointsReport::class]],
            'learning' => ['performance' => ['collection', PerformanceReport::class], 'certificates' => ['award']],
            'platform' => ['logins' => ['box-arrow-in-right', LoginsReport::class]],
        ],
        'teachers' => [
            'preparation' => [
                'performance' => ['collection', Teachers\PerformanceReport::class],
                'lesson-prep' => ['book', Teachers\LessonPrepReport::class],
                'weekly' => ['calendar-week', Teachers\WeeklyReport::class],
            ],
            'teacher-attendance' => [
                'absence' => ['person-x', Teachers\AbsenceReport::class],
                'period-recording' => ['check-square', Teachers\PeriodRecordingReport::class],
                'virtual-attendance' => ['camera-video', Teachers\VirtualAttendanceReport::class],
            ],
            'evaluation' => ['evaluated' => ['person', Teachers\EvaluatedReport::class], 'points' => ['star-fill', Teachers\PointsReport::class], 'certificates' => ['award']],
            'platform' => ['logins' => ['box-arrow-in-right', Teachers\LoginsReport::class]],
        ],
    ];

    public function groups(string $audience): array
    {
        abort_unless(isset(self::GROUPS[$audience]), 404);
        $groups = [];

        foreach (self::GROUPS[$audience] as $group => $definitions) {
            $cards = [];
            foreach ($definitions as $key => $definition) {
                [$icon, $handler] = $definition + [1 => null];
                $translation = __("reports_center.catalog.$audience.$key");
                $cards[$key] = [
                    'key' => $key,
                    'group' => $group,
                    'title' => $translation[0],
                    'description' => $translation[1],
                    'icon' => $icon,
                    'coming_soon' => $key === 'certificates',
                    'ready' => isset($handler),
                    'handler' => $handler ?? null,
                ];
            }
            $groups[$group] = ['label' => __("reports_center.groups.$group"), 'cards' => $cards];
        }

        return $groups;
    }

    public function find(string $audience, string $report): array
    {
        foreach ($this->groups($audience) as $group) {
            if (isset($group['cards'][$report]) && ! $group['cards'][$report]['coming_soon']) {
                return $group['cards'][$report];
            }
        }

        abort(404);
    }
}
