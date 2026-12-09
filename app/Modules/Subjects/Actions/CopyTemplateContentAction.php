<?php

namespace App\Modules\Subjects\Actions;

use App\Models\Subject;
use App\Modules\QuestionBankCore\Models\Standard;
use Illuminate\Database\Eloquent\Builder;

class CopyTemplateContentAction
{
    public function execute(Subject $template, Subject $copy): void
    {
        $template->load('units.lessons', 'domains');

        foreach ($template->units as $unit) {
            $copiedUnit = $copy->units()->firstOrCreate(
                ['name_ar' => $unit->name_ar],
                $unit->only(['name_en', 'sort_order']),
            );

            foreach ($unit->lessons as $lesson) {
                $copiedUnit->lessons()->firstOrCreate(
                    ['name_ar' => $lesson->name_ar],
                    $lesson->only(['name_en', 'sort_order']),
                );
            }
        }

        $domainIds = [];
        foreach ($template->domains as $domain) {
            $copiedDomain = $copy->domains()->firstOrCreate(
                ['name' => $domain->name],
                ['sort_order' => $domain->sort_order],
            );
            $domainIds[$domain->id] = $copiedDomain->id;
        }

        $standards = Standard::query()->where(fn (Builder $query) => $query
            ->where('subject_id', $template->id)
            ->orWhereIn('domain_id', array_keys($domainIds)))->get();

        foreach ($standards as $standard) {
            Standard::firstOrCreate([
                'subject_id' => $copy->id,
                'domain_id' => $domainIds[$standard->domain_id] ?? null,
                'name' => $standard->name,
            ], $standard->only(['code', 'sort_order', 'status']));
        }
    }
}
