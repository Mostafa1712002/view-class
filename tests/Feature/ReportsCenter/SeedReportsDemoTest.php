<?php

namespace Tests\Feature\ReportsCenter;

use App\Models\Role;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

final class SeedReportsDemoTest extends TestCase
{
    use DatabaseTransactions;

    public function test_reports_demo_creates_and_removes_its_inventoried_school(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql' || DB::connection()->getDatabaseName() !== 'viewclass_reports_test') {
            $this->markTestSkipped('Run against the migrated viewclass_reports_test MySQL database.');
        }

        foreach (['student', 'teacher', 'parent', 'school-admin'] as $slug) {
            Role::firstOrCreate(['slug' => $slug], ['name' => $slug]);
        }

        $originalStorage = storage_path();
        $temporaryStorage = sys_get_temp_dir().'/reports-demo-test-'.Str::uuid();
        $this->app->useStoragePath($temporaryStorage);
        try {
            $this->artisan('vc:reports-demo')->assertSuccessful();
            $path = storage_path('app/reports-demo.json');
            $inventory = json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);
            $schoolId = $inventory['school_id'];

            $this->assertDatabaseHas('schools', ['id' => $schoolId, 'name' => 'مدرسة رواني النموذجية (تجريبي)']);
            $this->assertSame(31, DB::table('users')->where('school_id', $schoolId)
                ->where('name', 'like', '% (تجريبي)')->where('email', 'like', '%@demo.invalid')->count());
            $this->assertSame(2, DB::table('classes')->whereIntegerInRaw('id', $inventory['rows']['classes'])
                ->where('name', 'like', '% (تجريبي)')->count());
            foreach ($inventory['rows'] as $table => $ids) {
                $this->assertSame(count($ids), DB::table($table)->whereIntegerInRaw('id', $ids)->count(), $table);
            }

            $untrackedLog = DB::table('activity_logs')->insertGetId([
                'school_id' => $schoolId, 'action' => 'login', 'description' => 'Untracked log',
            ]);
            $this->artisan('vc:reports-demo', ['--remove' => true])->assertFailed();
            $this->assertDatabaseHas('activity_logs', ['id' => $untrackedLog, 'school_id' => $schoolId]);
            $this->assertDatabaseHas('attendances', ['id' => $inventory['rows']['attendances'][0]]);
            $this->assertFileExists($path);
            DB::table('activity_logs')->where('id', $untrackedLog)->delete();

            $this->artisan('vc:reports-demo', ['--remove' => true])->assertSuccessful();
            $this->assertFileDoesNotExist($path);
            foreach ($inventory['rows'] as $table => $ids) {
                $this->assertSame(0, DB::table($table)->whereIntegerInRaw('id', $ids)->count(), $table);
            }
        } finally {
            $this->app->useStoragePath($originalStorage);
            File::deleteDirectory($temporaryStorage);
        }
    }
}
