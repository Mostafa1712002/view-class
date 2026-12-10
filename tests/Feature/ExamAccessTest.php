<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\ClassRoom;
use App\Models\Exam;
use App\Models\Notification;
use App\Models\Permission;
use App\Models\Role;
use App\Models\School;
use App\Models\Section;
use App\Models\StudentExam;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\BuildsAwwalPlusFixtures;
use Tests\TestCase;

class ExamAccessTest extends TestCase
{
    use BuildsAwwalPlusFixtures {
        refreshDatabase as private refreshFixtureDatabase;
    }

    private School $school;

    private ClassRoom $class;

    private User $owner;

    private Exam $exam;

    public function refreshDatabase(): void
    {
        config(['academic_calendar.fixed_terms_weeks' => true]);
        $this->refreshFixtureDatabase();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = School::factory()->create();
        $this->class = $this->classIn($this->school);
        AcademicYear::factory()->create(['school_id' => $this->school->id, 'is_current' => true]);
        $this->owner = $this->member('teacher', $this->school);
        $this->teaches($this->owner, $this->class);
        $this->exam = $this->examFor($this->owner, $this->class);
        $this->member('student', $this->school)->enrolledClasses()->attach($this->class);
    }

    public function test_outsiders_are_refused_on_every_exam_action_and_nobody_is_notified(): void
    {
        $otherSchool = School::factory()->create();
        $outsiders = [
            'teacher' => [$this->member('teacher', $this->school), $this->member('teacher', $otherSchool)],
            'admin' => [$this->member('school-admin', $otherSchool)],
        ];
        $attempt = StudentExam::create(['exam_id' => $this->exam->id, 'student_id' => User::factory()->create()->id, 'status' => 'in_progress']);
        $before = $this->exam->fresh()->getAttributes();
        $checked = 0;

        foreach ($outsiders as $area => $users) {
            foreach ($users as $user) {
                foreach (Route::getRoutes() as $route) {
                    if (! str_starts_with((string) $route->getName(), $area.'.exams.') || ! in_array('exam', $route->parameterNames(), true)) {
                        continue;
                    }
                    $parameters = array_intersect_key([
                        'exam' => $this->exam->id, 'question' => $this->exam->questions()->value('id'), 'studentExam' => $attempt->id,
                    ], array_flip($route->parameterNames()));
                    $this->actingAs($user)->call($route->methods()[0], route($route->getName(), $parameters), $this->payload())->assertForbidden();
                    $checked++;
                }
            }
        }

        $this->assertGreaterThan(50, $checked);
        $this->assertSame($before, $this->exam->fresh()->getAttributes());
        $this->assertSame(1, $this->exam->questions()->count());
        $this->assertSame(0, Notification::count());
        $this->assertSame(0, DB::table('exam_notified_students')->count());
    }

    public function test_the_owner_the_school_manager_and_the_super_admin_still_manage_the_exam(): void
    {
        $people = [
            'teacher' => $this->owner,
            'admin' => $this->member('school-admin', $this->school),
            'super' => $this->createSuperAdmin(),
        ];
        foreach ($people as $area => $user) {
            $prefix = $area === 'teacher' ? 'teacher.exams' : 'admin.exams';
            // A super-admin keeps access whatever school the header shows.
            $this->actingAs($user)->withSession(['scope.school_id' => $area === 'super' ? School::factory()->create()->id : $this->school->id]);
            foreach (['show', 'edit', 'questions.index'] as $page) {
                $this->get(route("{$prefix}.{$page}", $this->exam))->assertOk();
            }
            $this->put(route("{$prefix}.update", $this->exam), $this->payload(['title' => "By {$area}"]))->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame("By {$area}", $this->exam->fresh()->title);
            $this->post(route("{$prefix}.publish", $this->exam))->assertSessionHas('success');
        }
        $this->assertSame(1, Notification::count());
    }

    public function test_a_teacher_without_assigned_classes_picks_any_class_of_their_school_only(): void
    {
        $other = $this->classIn($this->school);
        $foreign = $this->classIn(School::factory()->create());
        DB::table('class_teacher')->delete();
        $this->actingAs($this->owner);

        foreach ([route('teacher.exams.create'), route('teacher.exams.edit', $this->exam)] as $url) {
            $this->get($url)->assertOk()->assertViewHas('classes',
                fn ($classes) => $classes->pluck('id')->sort()->values()->all() === [$this->class->id, $other->id]);
        }
        $this->post(route('teacher.exams.store'), $this->payload(['class_id' => $foreign->id]))->assertSessionHasErrors('class_id');
        $this->put(route('teacher.exams.update', $this->exam), $this->payload(['class_id' => $foreign->id]))->assertSessionHasErrors('class_id');
        $this->assertSame(1, Exam::count());

        $this->post(route('teacher.exams.store'), $this->payload(['class_id' => $other->id]))->assertSessionHasNoErrors();
        $this->assertSame(1, Exam::where('class_id', $other->id)->where('teacher_id', $this->owner->id)->count());

        $colleagues = $this->examFor($this->member('teacher', $this->school), $this->class);
        $this->put(route('teacher.exams.update', $colleagues), $this->payload())->assertForbidden();
    }

    public function test_a_question_of_another_exam_cannot_be_reached_through_an_own_exam(): void
    {
        $foreign = $this->examFor($this->member('teacher', $this->school), $this->class)->questions()->first();
        $this->actingAs($this->owner);
        $this->put(route('teacher.exams.questions.update', [$this->exam, $foreign]), ['question' => 'x', 'type' => 'essay', 'marks' => 9, 'order' => 7])->assertNotFound();
        $this->delete(route('teacher.exams.questions.destroy', [$this->exam, $foreign]))->assertNotFound();

        $this->actingAs($this->createSuperAdmin());
        $this->post(route('admin.exams.questions.reorder', $this->exam), ['questions' => [$this->exam->questions()->value('id'), $foreign->id]])->assertOk();
        $this->assertSame(['سؤال', 5], [$foreign->fresh()->question, (int) $foreign->fresh()->order]);
    }

    private function classIn(School $school): ClassRoom
    {
        return ClassRoom::factory()->create(['section_id' => Section::factory()->create(['school_id' => $school->id])->id]);
    }

    private function member(string $role, School $school): User
    {
        $role = Role::firstOrCreate(['slug' => $role], ['name' => $role]);
        $role->permissions()->syncWithoutDetaching(collect(['exams.view', 'exams.edit'])
            ->map(fn ($slug) => Permission::firstOrCreate(['slug' => $slug], ['name' => $slug])->id));
        $user = User::factory()->create(['school_id' => $school->id]);
        $user->roles()->attach($role);

        return $user;
    }

    private function teaches(User $teacher, ClassRoom $class): void
    {
        DB::table('class_teacher')->insert(['teacher_id' => $teacher->id, 'class_id' => $class->id]);
    }

    private function examFor(User $teacher, ClassRoom $class): Exam
    {
        $exam = Exam::create([
            'title' => 'اختبار', 'teacher_id' => $teacher->id, 'class_id' => $class->id, 'grade_level' => 3, 'term_number' => 1, 'type' => 'quiz',
            'subject_id' => Subject::factory()->create(['school_id' => $this->school->id])->id, 'academic_year_id' => AcademicYear::value('id'),
            'total_marks' => 5, 'pass_marks' => 3, 'attempts_allowed' => 1, 'max_exit_attempts' => 3, 'status' => 'draft',
        ]);
        $exam->questions()->create(['question' => 'سؤال', 'type' => 'essay', 'marks' => 5, 'order' => 5]);

        return $exam;
    }

    private function payload(array $attributes = []): array
    {
        return $attributes + [
            'title' => 'Changed', 'subject_id' => $this->exam->subject_id, 'class_id' => $this->class->id, 'grade_level' => 3,
            'term_number' => 1, 'type' => 'quiz', 'attempts_allowed' => 1, 'max_exit_attempts' => 3, 'pass_percentage' => 60,
        ];
    }
}
