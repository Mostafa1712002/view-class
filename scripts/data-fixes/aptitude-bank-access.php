<?php

/*
 * Read-only check for aptitude-bank-subjects.php: prints how many of the migrated aptitude banks each grade 12
 * teacher is offered per subject, using the exam page's own matching. Run it before and after, then compare.
 */

use App\Http\Controllers\Admin\ExamQuestionController;
use App\Models\ClassRoom;
use App\Models\Exam;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\DB;

$root = $argv[1] ?? '';
if (! is_file("$root/artisan")) {
    fwrite(STDERR, "Usage: php aptitude-bank-access.php <app root>\n");
    exit(1);
}
require "$root/vendor/autoload.php";
(require "$root/bootstrap/app.php")->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
DB::statement('SET SESSION TRANSACTION READ ONLY');

$names = ['نماذج القدرات الكمية', 'نماذج القدرات اللفظية', 'قدرات'];
$classes = ClassRoom::with('section')->where('grade_level', 12)->where('is_active', true)->get()->groupBy('section.school_id')->sortKeys();
$controller = app(ExamQuestionController::class);
$matching = new ReflectionMethod($controller, 'matchingBanks');
$others = [];

foreach ($classes as $schoolId => $schoolClasses) {
    foreach (Subject::where('school_id', $schoolId)->whereJsonContains('grade_levels', '12')->orderBy('id')->get() as $subject) {
        $aptitude = in_array($subject->name, $names, true);
        foreach (DB::table('subject_teacher')->where('subject_id', $subject->id)->orderBy('user_id')->distinct()->pluck('user_id') as $teacherId) {
            if (! $teacher = User::find($teacherId)) {
                continue;
            }
            $teacher->school_id = $schoolId; // in memory only: a teacher of two schools switches to this one
            auth()->setUser($teacher);
            $exam = (new Exam)->forceFill(['subject_id' => $subject->id, 'grade_level' => 12, 'term_number' => 1]);
            $exam->setRelation('subject', $subject)->setRelation('classRoom', $schoolClasses->first());
            try {
                $banks = $matching->invoke($controller, $exam)->where('external_platform', 'viewclass')->orderBy('id')->pluck('id')->all();
                $seen = count(array_filter($banks, fn ($id) => $id <= 74)).' quantitative, '.count(array_filter($banks, fn ($id) => $id >= 75 && $id <= 77)).' verbal';
            } catch (Throwable $exception) {
                $seen = 'no access: '.$exception->getMessage();
            }
            if ($aptitude) {
                echo "school $schoolId, {$subject->name} ({$subject->id}), teacher $teacherId: $seen\n";
            } else {
                $others[$seen] = ($others[$seen] ?? 0) + 1;
            }
        }
    }
}
foreach ($others as $seen => $count) {
    echo "other grade 12 subjects, $count teacher links: $seen\n";
}
