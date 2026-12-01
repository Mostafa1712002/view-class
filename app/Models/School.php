<?php

namespace App\Models;

use App\Modules\Promotion\Support\StandardGrades;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class School extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'can_add_awwal_plus',
        'educational_company_id',
        'name',
        'name_ar',
        'name_en',
        'branch',
        'branch_id',
        'sort_order',
        'educational_track',
        'stage',
        'city',
        'student_gender',
        'manager_user_id',
        'agent_user_id',
        'timezone',
        'default_language',
        'code',
        'logo',
        'stamp',
        'cover_image',
        'address',
        'phone',
        'fax',
        'email',
        'website',
        'facebook',
        'twitter',
        'instagram',
        'linkedin',
        'is_active',
        'settings',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'can_add_awwal_plus' => 'boolean',
        'settings' => 'array',
    ];

    /** School manager (المدير) — printed on student certificates. */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_user_id')->withTrashed();
    }

    /**
     * School agents (الوكلاء). pivot.print_on_certificate = printed on
     * certificates by default. schools.agent_user_id only mirrors the first one.
     */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'school_agents', 'school_id', 'user_id')
            ->withPivot('print_on_certificate')
            ->withTimestamps()
            ->orderBy('users.name');
    }

    public function educationalCompany(): BelongsTo
    {
        return $this->belongsTo(EducationalCompany::class);
    }

    /**
     * The school's educational complex (المجمع). Single source of truth is the
     * compound_school pivot — sync(array_filter([$id])) enforces at most one row
     * per school; do not add a schools.complex_id column (educational-companies-complexes card).
     */
    public function compounds(): BelongsToMany
    {
        return $this->belongsToMany(\App\Modules\QuestionBankCore\Models\Compound::class, 'compound_school', 'school_id', 'compound_id')
            ->withTimestamps();
    }

    public function branchRecord(): BelongsTo
    {
        return $this->belongsTo(\App\Modules\SchoolBranches\Models\SchoolBranch::class, 'branch_id');
    }

    public function smsSetting()
    {
        return $this->hasOne(\App\Modules\SmsServices\Models\SchoolSmsSetting::class);
    }

    public function smsSenders()
    {
        return $this->hasMany(\App\Modules\SmsServices\Models\SmsSender::class);
    }

    public function whatsappSetting()
    {
        return $this->hasOne(\App\Modules\Whatsapp\Models\SchoolWhatsappSetting::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function academicYears(): HasMany
    {
        return $this->hasMany(AcademicYear::class);
    }

    protected static function booted(): void
    {
        static::saved(function (School $school) {
            if ($school->wasChanged('student_gender') && $school->student_gender) {
                ClassRoom::whereIn('section_id', $school->sections()->select('id'))->update(['gender' => $school->student_gender]);
            }
        });
    }

    /**
     * Make sure the school has every standard grade of its stage (1-6 primary,
     * 7-9 intermediate, 10-12 secondary). Empty off-stage sections are removed,
     * and off-stage sections with linked data are only reported.
     * A legacy unnumbered section whose name already is a standard grade name
     * blocks creating that grade (it needs standardization, not a twin).
     *
     * @return array{added:list<string>,twin:list<string>,removed:list<string>,off_stage:list<array{name:string,classes:int,students:int}>}
     */
    public function syncStageGrades(bool $dryRun = false): array
    {
        $report = ['added' => [], 'twin' => [], 'removed' => [], 'off_stage' => []];
        $sections = $this->sections()->withCount('classes')->get();

        foreach (StandardGrades::all() as $ordinal => $grade) {
            if ($grade['level'] !== $this->stage || $sections->contains('grade_number', $ordinal)) {
                continue;
            }
            $twin = $sections->first(fn ($s) => $s->grade_number === null
                && in_array(trim((string) $s->name), [$grade['name'], $grade['label']], true));
            if ($twin) {
                $report['twin'][] = $twin->name;

                continue;
            }
            if (! $dryRun) {
                $this->sections()->create(['name' => $grade['name'], 'level' => $grade['level'], 'grade_number' => $ordinal]);
            }
            $report['added'][] = $grade['name'];
        }

        foreach ($sections as $s) {
            $level = $s->grade_number ? StandardGrades::level($s->grade_number) : $s->level;
            if ($this->stage && $level !== $this->stage) {
                if (! $dryRun && $s->classes_count === 0) {
                    $linked = collect([
                        ['classes', 'section_id'],
                        ['subject_teacher', 'section_id'],
                        ['subjects', 'section_id'],
                        ['users', 'section_id'],
                        ['class_visits', 'section_id'],
                        ['point_rule_settings', 'section_id'],
                        ['promotion_batch_items', 'from_section_id'],
                        ['promotion_batch_items', 'to_section_id'],
                    ])->contains(fn ($link) => Schema::hasColumn($link[0], $link[1])
                        && DB::table($link[0])->where($link[1], $s->id)->exists());

                    if (! $linked && $s->delete()) {
                        $report['removed'][] = $s->name;

                        continue;
                    }
                }
                $students = ClassRoom::where('section_id', $s->id)->withCount('students')->get()->sum('students_count');
                $report['off_stage'][] = ['name' => $s->name, 'classes' => $s->classes_count, 'students' => $students];
            }
        }

        return $report;
    }

    public function sections(): HasMany
    {
        return $this->hasMany(Section::class);
    }

    public function classes(): HasManyThrough
    {
        return $this->hasManyThrough(ClassRoom::class, Section::class);
    }

    public function currentAcademicYear(): ?AcademicYear
    {
        return $this->academicYears()->where('is_current', true)->first();
    }

    public function teachers(): HasMany
    {
        return $this->users()->whereHas('roles', function ($query) {
            $query->where('slug', 'teacher');
        });
    }

    public function students(): HasMany
    {
        return $this->users()->whereHas('roles', function ($query) {
            $query->where('slug', 'student');
        });
    }
}
