<?php

namespace Tests\Feature\ViewClassSync;

use App\Models\BankQuestion;
use App\Models\School;
use App\Models\User;
use App\Modules\ViewClassSync\Support\GradeMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * vc:sync-viewclass against a small synthetic snapshot (no real data).
 * The full suite does not migrate on sqlite; run with a MySQL test DB:
 *   DB_CONNECTION=mysql DB_DATABASE=<scratch db> php artisan test --filter=SyncViewClassCommandTest
 */
class SyncViewClassCommandTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Http::preventStrayRequests();
        Http::fake(['img.example/*' => Http::response('JPEGDATA', 200, ['Content-Type' => 'image/jpeg'])]);
        $this->dir = sys_get_temp_dir().'/vc-sync-test-'.uniqid();
        $this->writeSnapshot();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_second_run_creates_and_updates_nothing(): void
    {
        $this->artisan('vc:sync-viewclass', ['dir' => $this->dir])->assertSuccessful();
        $users = User::count();
        $questions = BankQuestion::count();

        $this->artisan('vc:sync-viewclass', ['dir' => $this->dir])
            ->expectsOutputToContain('Totals: 0 created, 0 updated')
            ->assertSuccessful();

        $this->assertSame($users, User::count());
        $this->assertSame($questions, BankQuestion::count());
    }

    public function test_imports_the_snapshot_by_the_documented_rules(): void
    {
        $this->artisan('vc:sync-viewclass', ['dir' => $this->dir])->assertSuccessful();

        $school = School::where('code', 'VC-900')->firstOrFail();
        $this->assertSame('girls', $school->student_gender);

        $student = User::where('national_id', '1000000001')->firstOrFail();
        $this->assertTrue(Hash::check('1000000001', $student->password));
        $this->assertSame('1000000001', decrypt($student->plain_password_for_card));
        $this->assertNotNull($student->class_room_id);
        $this->assertTrue(DB::table('class_student')->where('student_id', $student->id)->exists());

        // graduated student imported as an inactive graduate with no class; supervisor imported as staff
        $graduate = User::where('national_id', '1000000002')->firstOrFail();
        $this->assertNotNull($graduate->graduated_at);
        $this->assertFalse((bool) $graduate->is_active);
        $this->assertFalse(DB::table('class_student')->where('student_id', $graduate->id)->exists());
        $supervisor = User::where('username', 'supervisor1')->firstOrFail();
        $this->assertSame('supervisor', $supervisor->jobTitle?->slug);
        $this->assertSame(0, $supervisor->roles()->count()); // job title only, never school-admin
        $this->assertTrue(User::where('username', 'admin1')->firstOrFail()->roles()->where('slug', 'school-admin')->exists());
        $this->assertTrue(User::where('national_id', '2000000001')->firstOrFail()->roles()->where('slug', 'teacher')->exists());

        // image-only question → full-image question with a local file; text question → plain text
        $image = BankQuestion::where('external_platform', 'viewclass')->where('external_id', '501')->firstOrFail();
        $this->assertTrue($image->is_full_image_question);
        Storage::disk('public')->assertExists($image->attachment_path);
        $text = BankQuestion::where('external_id', '502')->firstOrFail();
        $this->assertSame('كم يساوي 2 + 2؟', $text->body_ar);
        $this->assertSame(1, $text->answer_data['correct']);
        $this->assertSame(1, $text->answers()->where('is_correct', true)->count());
        $this->assertTrue(DB::table('question_bank_schools')->where('school_id', $school->id)->exists());
    }

    public function test_existing_user_is_linked_without_touching_password_or_school(): void
    {
        $other = School::factory()->create();
        $existing = User::factory()->create([
            'national_id' => '1000000001', 'school_id' => $other->id, 'password' => Hash::make('keep-me'),
        ]);

        $this->artisan('vc:sync-viewclass', ['dir' => $this->dir])->assertSuccessful();
        $this->artisan('vc:sync-viewclass', ['dir' => $this->dir])->assertSuccessful();

        $existing->refresh();
        $this->assertSame(1, User::where('national_id', '1000000001')->count());
        $this->assertTrue(Hash::check('keep-me', $existing->password));
        $this->assertSame($other->id, $existing->school_id);
        $this->assertTrue($existing->roles()->where('slug', 'student')->exists());
        $this->assertTrue(DB::table('class_student')->where('student_id', $existing->id)->exists());
    }

    public function test_parents_are_linked_to_their_children(): void
    {
        $this->artisan('vc:sync-viewclass', ['dir' => $this->dir])->assertSuccessful();

        $student = User::where('national_id', '1000000001')->firstOrFail();
        $father = User::where('national_id', '3000000001')->firstOrFail();
        $mother = User::where('username', 'mother9')->firstOrFail(); // only known from the child's row

        $this->assertTrue($father->roles()->where('slug', 'parent')->exists());
        $this->assertDatabaseHas('parent_student', ['parent_id' => $father->id, 'student_id' => $student->id, 'relationship' => 'father', 'is_primary' => 1]);
        $this->assertDatabaseHas('parent_student', ['parent_id' => $mother->id, 'student_id' => $student->id, 'relationship' => 'mother']);
        $this->assertSame('female', $mother->gender);
        $this->assertSame('male', $father->gender); // girls' school, but the source says father
    }

    public function test_dry_run_writes_nothing(): void
    {
        $users = User::count();

        $this->artisan('vc:sync-viewclass', ['dir' => $this->dir, '--dry-run' => true])->assertSuccessful();

        $this->assertSame($users, User::count());
        $this->assertSame(0, DB::table('source_links')->count());
        $this->assertSame(0, School::where('code', 'VC-900')->count());
        Http::assertNothingSent();
    }

    public function test_grade_names_map_to_local_grades(): void
    {
        $this->assertSame(12, GradeMap::resolve('الثالث الثانوي')['grade_number']);
        $this->assertSame(['name' => 'الثاني دولي', 'grade_number' => 2, 'grade_level' => 2, 'level' => 'primary'], GradeMap::resolve('الثاني دولي'));
        $this->assertSame([-2, -1, 0], array_map(fn ($n) => GradeMap::resolve("{$n} رياض الأطفال")['grade_level'], ['الأول', 'الثاني', 'الثالث']));
        $this->assertNull(GradeMap::resolve('مستوى غير معروف'));
    }

    private function writeSnapshot(): void
    {
        $put = function (string $path, array $data): void {
            File::ensureDirectoryExists(dirname($this->dir.'/'.$path));
            File::put($this->dir.'/'.$path, json_encode($data, JSON_UNESCAPED_UNICODE));
        };
        $student = fn (array $o) => $o + [
            'name' => 'طالب تجريبي', 'first_name' => 'طالب', 'father_name' => 'أب', 'grand_father_name' => 'جد', 'last_name' => 'عائلة',
            'en_name' => null, 'gender' => 'female', 'birthdate' => '2015-01-02', 'mobile_number' => '', 'email' => '',
            'grade' => 'الأول الابتدائي', 'grade_id' => 11, 'class' => '1', 'class_id' => 21, 'graduated' => null, 'is_licensed' => 1,
            'father_id' => null, 'mother_id' => null, 'father_user_name' => null, 'mother_user_name' => null,
            'father_identity_number' => null, 'mother_identity_number' => null, 'father_mobile_number' => null, 'mother_mobile_number' => null,
        ];

        $put('selector.json', [
            'schools_groups' => [['id' => 1, 'title' => 'شركة تجريبية']],
            'schools' => [['id' => 900, 'title' => 'مدرسة تجريبية']],
            'season_id' => 5, 'seasons' => [['id' => 5, 'title' => 'الفصل الدراسي الأول 2026 - 2027']],
        ]);
        $put('schools.json', [[
            'id' => 900, 'title' => ['ar' => 'مدرسة تجريبية', 'en' => 'Test School'], 'gender' => 'female', 'level' => 1,
            'is_active' => 'yes', 'students_count' => 1, 'timezone' => 'Asia/Riyadh', 'default_language' => 'ar',
        ]]);
        $put('900/students.json', [
            $student(['id' => 1, 'identity_number' => '1000000001', 'username' => '1000000001',
                'father_id' => 31, 'mother_id' => 32, 'mother_user_name' => 'mother9']),
            $student(['id' => 2, 'identity_number' => '1000000002', 'username' => '1000000002', 'grade' => 'Graduated',
                'grade_id' => null, 'class_id' => null, 'graduated' => ['id' => 1]]),
        ]);
        $put('900/teachers.json', [[
            'id' => 41, 'name' => 'معلمة تجريبية', 'identity_number' => '2000000001', 'username' => '2000000001',
            'email' => 'teacher@example.test', 'mobile_number' => '', 'teacher' => ['speciality' => 'رياضيات', 'job_number' => '7'],
        ]]);
        $put('900/users.json', [
            ['id' => 51, 'name' => 'مديرة', 'username' => 'admin1', 'roles' => [['school_id' => 900, 'role_id' => 16, 'role_title' => 'مدير نظام مدرسة']]],
            ['id' => 52, 'name' => 'مشرفة', 'username' => 'supervisor1', 'roles' => [['school_id' => 900, 'role_id' => 5, 'role_title' => 'مشرف']]],
        ]);
        $put('900/parents.json', [[
            'id' => 31, 'name' => 'ولي أمر تجريبي', 'identity_number' => '3000000001', 'username' => '3000000001',
            'email' => null, 'mobile_number' => '0500000000', 'childs' => [['id' => 1, 'relation' => 'father', 'name' => 'x']],
        ]]);
        $put('900/subjects.json', [[
            'id' => 61, 'title' => 'الرياضيات', 'title_en' => 'Math', 'grade' => 'الأول الابتدائي', 'order' => 1,
            'teacherLecture' => [['class_id' => 21, 'user_id' => 41, 'grade_id' => 11]],
        ]]);
        $put('900/books.json', []);
        $put('900/question_banks.json', [[
            'id' => 77, 'title' => 'بنك', 'title_ar' => 'بنك تجريبي', 'subject' => 'نماذج القدرات الكمية', 'grade' => 'الثالث الثانوي',
        ]]);
        $mc = fn (int $correct) => array_map(fn ($i) => ['answer' => (string) ($i + 3), 'correct_answer' => (int) ($i === $correct)], range(0, 3));
        $put('questions/77.json', [
            ['id' => 501, 'answer_type' => 'multipleChoice', 'score' => '1', 'difficulty_level' => 1,
                'question' => '<img src="https://img.example/uploads/q/501.jpg">', 'multiple_choice' => $mc(0)],
            ['id' => 502, 'answer_type' => 'multipleChoice', 'score' => '1', 'difficulty_level' => 1,
                'question' => '<p>كم يساوي 2&nbsp;+ 2؟</p>', 'multiple_choice' => $mc(1)],
        ]);
    }
}
