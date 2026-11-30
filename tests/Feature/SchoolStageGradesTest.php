<?php

namespace Tests\Feature;

use App\Models\ClassRoom;
use App\Models\School;
use App\Models\Section;
use Tests\TestCase;

class SchoolStageGradesTest extends TestCase
{
    public function test_stage_creates_its_grades_and_change_adds_without_deleting(): void
    {
        $school = School::factory()->create(['stage' => 'intermediate']);
        $school->syncStageGrades();
        $this->assertSame([7, 8, 9], $school->sections()->orderBy('grade_number')->pluck('grade_number')->all());
        $this->assertSame('الصف الأول المتوسط', $school->sections()->where('grade_number', 7)->value('name'));

        ClassRoom::factory()->create(['section_id' => $school->sections()->where('grade_number', 7)->value('id')]);

        $school->update(['stage' => 'secondary']);
        $r = $school->syncStageGrades();
        $this->assertSame([7, 8, 9, 10, 11, 12], $school->sections()->orderBy('grade_number')->pluck('grade_number')->all());
        $this->assertCount(3, $r['off_stage']);
        $this->assertSame(1, $r['off_stage'][0]['classes']);

        $this->assertSame([], $school->syncStageGrades()['added'], 'idempotent');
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
