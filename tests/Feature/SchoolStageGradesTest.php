<?php

namespace Tests\Feature;

use App\Models\ClassRoom;
use App\Models\School;
use App\Models\Section;
use Tests\TestCase;

class SchoolStageGradesTest extends TestCase
{
    public function test_stage_creates_its_grades_and_change_keeps_grades_with_classes(): void
    {
        $school = School::factory()->create(['stage' => 'intermediate']);
        $school->syncStageGrades();
        $this->assertSame([7, 8, 9], $school->sections()->orderBy('grade_number')->pluck('grade_number')->all());
        $this->assertSame('الصف الأول المتوسط', $school->sections()->where('grade_number', 7)->value('name'));

        ClassRoom::factory()->create(['section_id' => $school->sections()->where('grade_number', 7)->value('id')]);

        $school->update(['stage' => 'secondary']);
        $r = $school->syncStageGrades();
        $this->assertSame([7, 10, 11, 12], $school->sections()->orderBy('grade_number')->pluck('grade_number')->all());
        $this->assertCount(1, $r['off_stage']);
        $this->assertSame(1, $r['off_stage'][0]['classes']);

        $this->assertSame([], $school->syncStageGrades()['added'], 'idempotent');
    }

    public function test_sync_removes_empty_off_stage_grades_except_in_dry_run(): void
    {
        $school = School::factory()->create(['stage' => 'secondary']);
        $empty = $school->sections()->create(['name' => 'الصف الأول الابتدائي', 'level' => 'primary', 'grade_number' => 1]);
        $occupied = $school->sections()->create(['name' => 'الصف الثاني الابتدائي', 'level' => 'primary', 'grade_number' => 2]);
        ClassRoom::factory()->create(['section_id' => $occupied->id]);

        $dry = $school->syncStageGrades(dryRun: true);
        $this->assertSame([], $dry['removed']);
        $this->assertModelExists($empty);
        $this->assertModelExists($occupied);

        $report = $school->syncStageGrades();
        $this->assertSame([$empty->name], $report['removed']);
        $this->assertSame([$occupied->name], array_column($report['off_stage'], 'name'));
        $this->assertModelMissing($empty);
        $this->assertModelExists($occupied);
    }

    public function test_unnumbered_twin_blocks_duplicate_and_dry_run_writes_nothing(): void
    {
        $school = School::factory()->create(['stage' => 'secondary']);
        Section::create(['school_id' => $school->id, 'name' => 'الصف الأول الثانوي', 'level' => 'secondary']);

        $dry = $school->syncStageGrades(dryRun: true);
        $this->assertSame(1, $school->sections()->count());
        $this->assertSame(['الصف الأول الثانوي'], $dry['twin']);
        $this->assertCount(2, $dry['added']);

        $school->syncStageGrades();
        $this->assertSame(3, $school->sections()->count());
        $this->assertNull($school->sections()->where('grade_number', 10)->first());
    }
}
