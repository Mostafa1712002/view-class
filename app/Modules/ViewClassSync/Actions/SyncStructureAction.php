<?php

namespace App\Modules\ViewClassSync\Actions;

use App\Models\AcademicTerm;
use App\Models\AcademicYear;
use App\Models\Book;
use App\Models\ClassRoom;
use App\Models\EducationalCompany;
use App\Models\School;
use App\Models\Section;
use App\Models\Subject;
use App\Modules\ViewClassSync\DTOs\SyncReport;
use App\Modules\ViewClassSync\Repositories\Contracts\ViewClassSyncRepository;
use App\Modules\ViewClassSync\Support\GradeMap;
use App\Modules\ViewClassSync\Support\SnapshotReader;
use App\Support\FixedTermWeek;

/**
 * Company, schools, current year/term, grades (sections), classes, subjects, books.
 */
final class SyncStructureAction
{
    public function __construct(private ViewClassSyncRepository $repo) {}

    public function execute(SnapshotReader $src, SyncReport $report): void
    {
        $companyId = null;
        if ($src->company) {
            [$company, $status] = $this->repo->syncLinked('company', $src->company['id'], EducationalCompany::class, [
                'name_ar' => $src->company['title'], 'name_en' => $src->company['title'],
            ], ['status' => 'active']);
            $companyId = $company->getKey();
            $report->add('global', 'company', $status);
        }

        [$yearName, $yearStart, $yearEnd, $termName] = $this->season($src->seasonTitle);
        $classSizes = $this->classSizes($src);

        foreach ($src->schools as $sid => $s) {
            [$school, $status] = $this->repo->syncLinked('school', $sid, School::class, $this->schoolAttributes($s, $companyId), [
                'code' => 'VC-'.$sid,
            ]);
            $report->add($sid, 'school', $status);
            $schoolId = $school->getKey();

            [$yearId, $status] = $this->repo->currentYearId($schoolId, $yearName, $yearStart, $yearEnd, $termName);
            $report->add($sid, 'academic_year', $status);
            $this->syncYears($src, $sid, $schoolId, $yearId, $report);

            $sectionGender = ($s['gender'] ?? null) === 'female' ? 'female' : 'male';
            foreach ($src->grades[$sid] ?? [] as $gradeName => $_) {
                $g = GradeMap::resolve($gradeName);
                if (! $g) {
                    $report->note('grades not mapped (unknown grade name)');

                    continue;
                }
                [, $status] = $this->repo->syncLinked('grade', $sid.':'.$gradeName, Section::class, [
                    'school_id' => $schoolId, 'name' => $g['name'], 'level' => $g['level'],
                    'grade_number' => $g['grade_number'], 'gender' => $sectionGender,
                ], ['is_active' => true]);
                $report->add($sid, 'grade', $status);
            }

            foreach ($src->classes as $cid => $c) {
                if ($c['school'] !== $sid) {
                    continue;
                }
                $g = GradeMap::resolve($c['grade']);
                $sectionId = $this->repo->linkedId('grade', $sid.':'.$c['grade']);
                if (! $g || ! $sectionId) {
                    $report->note('classes skipped (grade not mapped)');

                    continue;
                }
                [, $status] = $this->repo->syncLinked('class', $cid, ClassRoom::class, [
                    'section_id' => $sectionId, 'academic_year_id' => $yearId, 'name' => $c['name'],
                    'grade_level' => $g['grade_level'], 'gender' => $this->schoolGender($s),
                    'capacity' => max($c['capacity'] ?? 30, $classSizes[$cid] ?? 0, 1),
                ], ['is_active' => $c['active'] ?? true]);
                $report->add($sid, 'class', $status);
            }

            foreach ($src->subjects as $subId => $sub) {
                if ($sub['school'] !== $sid) {
                    continue;
                }
                $g = $sub['grade'] !== '' ? GradeMap::resolve($sub['grade']) : null;
                [, $status] = $this->repo->syncLinked('subject', $subId, Subject::class, [
                    'school_id' => $schoolId, 'name' => $sub['title'], 'name_en' => $sub['title_en'],
                    'grade_levels' => $g ? [(string) $g['grade_level']] : null,
                    'certificate_order' => max(0, min(65535, $sub['order'])),
                    'source' => 'viewclass',
                ], ['is_active' => true]);
                $report->add($sid, 'subject', $status);
            }

            $termId = $this->repo->currentTermId($yearId);
            $fixedTerm = [];
            if (FixedTermWeek::enabled()) {
                $term = $termId ? AcademicTerm::find($termId) : null;
                $fixedTerm['term_number'] = FixedTermWeek::termNumberFromName($term?->name, $term?->sort_order);
            }

            foreach ($src->books as $bookId => $b) {
                if ($b['school'] !== $sid) {
                    continue;
                }
                $subjectId = $this->repo->linkedId('subject', $b['subject']);
                if (! $subjectId || ! $b['url']) {
                    $report->note('books skipped (subject not imported or no file url)');

                    continue;
                }
                [, $status] = $this->repo->syncLinked('book', $bookId, Book::class, [
                    'school_id' => $schoolId, 'subject_id' => $subjectId,
                    'grade_level' => ($g = GradeMap::resolve($b['grade'])) ? $g['grade_number'] : null,
                    'academic_term_id' => $termId, 'title' => mb_substr($b['title'], 0, 255),
                    'description' => $b['description'], 'source' => 'external_url', 'external_url' => $b['url'],
                ] + $fixedTerm, ['is_active' => true, 'is_ministry' => false]);
                $report->add($sid, 'book', $status);
            }
        }
    }

    /**
     * Past years + every term (years.getList, full layout). The source's current year is
     * linked to the local current year; past years are created non-current, so the current
     * year/term the app works with never moves. Needed to date attendance history.
     */
    private function syncYears(SnapshotReader $src, int $sid, int $schoolId, int $currentYearId, SyncReport $report): void
    {
        foreach ($src->years as $yid => $y) {
            if ($y['school'] !== $sid) {
                continue;
            }
            if ($y['current']) {
                if (! $this->repo->linkedId('year', $yid)) {
                    $this->repo->link('year', $yid, $currentYearId, false);
                }
                $localYear = $currentYearId;
            } else {
                [, $start, $end] = $this->season($y['title']);
                [$model, $status] = $this->repo->syncLinked('year', $yid, AcademicYear::class, [
                    'school_id' => $schoolId, 'name' => $y['title'], 'start_date' => $start, 'end_date' => $end,
                ], ['is_current' => false, 'is_active' => true]);
                $report->add($sid, 'academic_year', $status);
                $localYear = $model->getKey();
            }
            foreach ($y['seasons'] as $se) {
                if ($se['current']) {
                    if (! $this->repo->linkedId('term', $se['id']) && ($termId = $this->repo->currentTermId($localYear))) {
                        $this->repo->link('term', $se['id'], $termId, false);
                    }

                    continue;
                }
                [, $status] = $this->repo->syncLinked('term', $se['id'], AcademicTerm::class, [
                    'academic_year_id' => $localYear, 'name' => $se['title'], 'sort_order' => max(0, $se['sort']),
                ], ['is_current' => false]);
                $report->add($sid, 'term', $status);
            }
        }
    }

    private function schoolAttributes(array $s, ?int $companyId): array
    {
        $title = is_array($s['title']) ? $s['title'] : ['ar' => (string) $s['title']];
        $email = trim((string) ($s['email'] ?? ''));
        $text = fn (string $k, int $max = 255) => ($v = trim((string) ($s[$k] ?? ''))) === '' ? null : mb_substr($v, 0, $max);

        return [
            'educational_company_id' => $companyId,
            'name' => trim($title['ar'] ?? ''),
            'name_ar' => trim($title['ar'] ?? ''),
            'name_en' => trim($title['en'] ?? '') ?: null,
            'sort_order' => isset($s['sort_order']) ? (int) $s['sort_order'] : null,
            'educational_track' => (int) ($s['level'] ?? 0) === 99 ? 'international' : 'national',
            'stage' => [1 => 'primary', 2 => 'intermediate', 3 => 'secondary'][(int) ($s['level'] ?? 0)] ?? null,
            'student_gender' => $this->schoolGender($s),
            'timezone' => $text('timezone', 64) ?? 'Asia/Riyadh',
            'default_language' => ($s['default_language'] ?? 'ar') === 'en' ? 'en' : 'ar',
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
            'phone' => $text('phone_number'),
            'fax' => $text('fax_number'),
            'address' => $text('address', 2000),
            'website' => $text('website'),
            'facebook' => $text('facebook'),
            'twitter' => $text('twitter'),
            'instagram' => $text('instagram'),
            'linkedin' => $text('linkedin'),
            'is_active' => ($s['is_active'] ?? 'yes') === 'yes',
        ];
    }

    private function schoolGender(array $s): string
    {
        return ['male' => 'boys', 'female' => 'girls'][$s['gender'] ?? ''] ?? 'mixed';
    }

    /**
     * Year/term names from the source's current season, e.g. «الفصل الدراسي الأول 2026 - 2027».
     * ponytail: the source season has no dates; year = Aug 1 → Jun 30 of its two years.
     *
     * @return array{0:string,1:string,2:string,3:string}
     */
    private function season(?string $title): array
    {
        $title = (string) $title;
        if (preg_match('/(\d{4})\s*-\s*(\d{4})/', $title, $m)) {
            $term = trim(preg_replace('/\s*\d{4}\s*-\s*\d{4}\s*/', ' ', $title) ?? '') ?: 'الفصل الدراسي الأول';

            return ["{$m[1]} - {$m[2]}", "{$m[1]}-08-01", "{$m[2]}-06-30", $term];
        }
        $y = (int) date('n') >= 8 ? (int) date('Y') : (int) date('Y') - 1;

        return [$y.' - '.($y + 1), "{$y}-08-01", ($y + 1).'-06-30', $title ?: 'الفصل الدراسي الأول'];
    }

    /** @return array<int,int> source class id => enrolled students */
    private function classSizes(SnapshotReader $src): array
    {
        $n = [];
        foreach ($src->people as $p) {
            foreach ($p['enrolments'] as $e) {
                if ($e['class']) {
                    $n[$e['class']] = ($n[$e['class']] ?? 0) + 1;
                }
            }
        }

        return $n;
    }
}
