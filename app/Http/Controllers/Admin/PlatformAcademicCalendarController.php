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

    public function switchTerm(Request $request)
    {
        abort_unless(PlatformCalendar::enabled(), 404);

        $validated = $request->validate(['term' => 'required|integer|in:1,2']);
        $target = (int) $validated['term'];

        $changed = DB::transaction(function () use ($target) {
            $years = AcademicYear::current()->orderBy('id')->lockForUpdate()->get();
            $schoolCounts = PlatformCalendar::currentYearSchoolCounts($years);
            $changed = ['schools' => 0, 'years' => 0];

            foreach ($years as $year) {
                $terms = $year->terms()->orderBy('id')->lockForUpdate()->get();
                $sortOrder = $terms->last()?->sort_order ?? 0;

                while ($terms->count() < $target) {
                    $position = $terms->count() + 1;
                    $terms->push($year->terms()->create([
                        'name' => __("schools.switch_term.names.{$position}", [], 'ar'),
                        'sort_order' => ++$sortOrder,
                        'start_date' => null,
                        'end_date' => null,
                        'is_current' => false,
                    ]));
                }

                $term = $terms[$target - 1];
                $cleared = AcademicTerm::where('academic_year_id', $year->id)
                    ->where('id', '!=', $term->id)
                    ->where('is_current', true)
                    ->update(['is_current' => false]);
                $needsCurrent = ! $term->is_current;

                if ($needsCurrent) {
                    $term->update(['is_current' => true]);
                }

                if ($cleared || $needsCurrent) {
                    $changed['years']++;
                    $changed['schools'] += $schoolCounts[$year->id] ?? 0;
                }
            }

            return $changed;
        }, 3);

        return back()->with('success', __('schools.switch_term.success', $changed, 'ar'));
    }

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
