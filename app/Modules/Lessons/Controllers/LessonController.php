<?php

namespace App\Modules\Lessons\Controllers;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\ClassRoom;
use App\Models\Section;
use App\Models\Subject;
use App\Models\User;
use App\Modules\Lessons\Actions\CreateLessonAction;
use App\Modules\Lessons\Actions\UpdateLessonAction;
use App\Modules\Lessons\DTOs\LessonDto;
use App\Modules\Lessons\Http\Requests\LessonRequest;
use App\Modules\Lessons\Repositories\Contracts\LessonRepository;
use App\Modules\Users\Controllers\Concerns\HasSchoolScope;
use Illuminate\Http\Request;
use RuntimeException;

class LessonController extends Controller
{
    use HasSchoolScope;

    public function __construct(private LessonRepository $lessons) {}

    protected function authorizeAccess(): void
    {
        $user = auth()->user();
        if (!$user || (!$user->isSuperAdmin() && !$user->isSchoolAdmin() && !\App\Modules\Users\Support\StaffAccess::actsAsSchoolAdmin($user))) {
            abort(403, trans('lessons_admin.errors.unauthorized'));
        }
    }

    protected function schoolIdForWrite(): ?int
    {
        $user = auth()->user();
        return $user->isSuperAdmin() ? null : $user->school_id;
    }

    public function index(Request $request)
    {
        $this->authorizeAccess();
        $schoolId = $this->scopedSchoolId();

        $filters = $request->only(['class_id', 'section_id', 'teacher_id', 'subject_id', 'day_of_week', 'search']);
        $lessons = $this->lessons->paginate($schoolId, $filters, 20);

        [$classes, $sections, $teachers, $subjects] = $this->referenceData();

        return view('admin.lessons.index', compact('lessons', 'filters', 'classes', 'sections', 'teachers', 'subjects'));
    }

    public function create()
    {
        $this->authorizeAccess();

        [$classes, $sections, $teachers, $subjects, $years] = $this->formData();

        $lesson = null;
        return view('admin.lessons.form', compact('lesson', 'classes', 'sections', 'teachers', 'subjects', 'years'));
    }

    public function store(LessonRequest $request, CreateLessonAction $action)
    {
        try {
            $lesson = $action->execute(LessonDto::fromArray($request->validated()));
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.lessons.index')
            ->with('success', trans('lessons_admin.flash.created'));
    }

    public function edit(int $id)
    {
        $this->authorizeAccess();
        $schoolId = $this->scopedSchoolId();

        $lesson = $this->lessons->find($id, $schoolId);
        if (!$lesson) {
            abort(404);
        }

        [$classes, $sections, $teachers, $subjects, $years] = $this->formData();

        return view('admin.lessons.form', compact('lesson', 'classes', 'sections', 'teachers', 'subjects', 'years'));
    }

    public function update(LessonRequest $request, UpdateLessonAction $action, int $id)
    {
        $schoolId = $this->schoolIdForWrite();
        $lesson = $this->lessons->find($id, $schoolId);
        if (!$lesson) {
            abort(404);
        }

        try {
            $action->execute($lesson, LessonDto::fromArray($request->validated()));
        } catch (RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('admin.lessons.index')
            ->with('success', trans('lessons_admin.flash.updated'));
    }

    public function destroy(int $id)
    {
        $this->authorizeAccess();
        $schoolId = $this->schoolIdForWrite();

        $lesson = $this->lessons->find($id, $schoolId);
        if (!$lesson) {
            abort(404);
        }

        $lesson->delete();

        return redirect()
            ->route('admin.lessons.index')
            ->with('success', trans('lessons_admin.flash.deleted'));
    }

    /**
     * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection, 2: \Illuminate\Support\Collection, 3: \Illuminate\Support\Collection}
     */
    private function referenceData(): array
    {
        return [
            ClassRoom::forActiveSchool()->with('section')->orderBy('name')->get(),
            Section::forActiveSchool()->orderBy('name')->get(),
            User::forActiveSchool()->whereHas('roles', fn ($q) => $q->where('slug', 'teacher'))->orderBy('name')->get(),
            Subject::forActiveSchool()->orderBy('name')->get(),
        ];
    }

    /**
     * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection, 2: \Illuminate\Support\Collection, 3: \Illuminate\Support\Collection, 4: \Illuminate\Support\Collection}
     */
    private function formData(): array
    {
        [$classes, $sections, $teachers, $subjects] = $this->referenceData();

        $years = AcademicYear::forActiveSchool()->orderByDesc('id')->get();

        return [$classes, $sections, $teachers, $subjects, $years];
    }
}
