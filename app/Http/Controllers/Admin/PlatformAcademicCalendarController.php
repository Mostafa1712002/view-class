<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\School\SchoolAcademicYearController;
use App\Http\Controllers\Controller;
use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\StudyWeek;
use App\Support\PlatformCalendar;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlatformAcademicCalendarController extends Controller
{
    public function __construct(private SchoolAcademicYearController $calendar) {}

    public function storeYear(Request $request)
    {
        abort_unless(PlatformCalendar::enabled(), 404);

        return DB::transaction(fn () => $this->calendar->storeYear($request, null), 3);
    }

    public function setCurrentYear(AcademicYear $year)
    {
        abort_unless(PlatformCalendar::enabled() && $year->school_id === null, 404);

        DB::transaction(fn () => $year->setAsCurrent(), 3);

        return back()->with('success', __('schools.year_set_current'));
    }

    public function destroyYear(AcademicYear $year)
    {
        abort_unless(PlatformCalendar::enabled() && $year->school_id === null, 404);

        $deleted = DB::transaction(function () use ($year) {
            $year = AcademicYear::whereKey($year->id)->lockForUpdate()->firstOrFail();

            foreach (['academic_terms', 'classes', 'subjects', 'grade_reports', 'exams', 'attendances',
                'schedules', 'files', 'grades', 'assignments', 'teacher_attendances'] as $table) {
                if (DB::table($table)->where('academic_year_id', $year->id)->exists()) {
                    return false;
                }
            }

            return $year->delete();
        });

        return $deleted
            ? back()->with('success', __('common.deleted_successfully'))
            : back()->with('error', __('schools.platform_year_in_use'));
    }

    public function storeTerm(Request $request, AcademicYear $year)
    {
        abort_unless(PlatformCalendar::enabled(), 404);

        return $this->calendar->storeTerm($request, null, $year);
    }

    public function setCurrentTerm(AcademicYear $year, AcademicTerm $term)
    {
        abort_unless(PlatformCalendar::enabled(), 404);

        return $this->calendar->setCurrentTerm(null, $year, $term);
    }

    public function destroyTerm(AcademicYear $year, AcademicTerm $term)
    {
        abort_unless(PlatformCalendar::enabled(), 404);

        return $this->calendar->destroyTerm(null, $year, $term);
    }

    public function storeWeek(Request $request, AcademicYear $year, AcademicTerm $term)
    {
        abort_unless(PlatformCalendar::enabled(), 404);

        return DB::transaction(function () use ($request, $year, $term) {
            $term = AcademicTerm::whereKey($term->id)->lockForUpdate()->firstOrFail();

            return $this->calendar->storeWeek($request, null, $year, $term);
        }, 3);
    }

    public function destroyWeek(AcademicYear $year, AcademicTerm $term, StudyWeek $week)
    {
        abort_unless(PlatformCalendar::enabled(), 404);

        return $this->calendar->destroyWeek(null, $year, $term, $week);
    }
}
