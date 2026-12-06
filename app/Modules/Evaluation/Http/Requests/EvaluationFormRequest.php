<?php

namespace App\Modules\Evaluation\Http\Requests;

use App\Modules\Evaluation\Enums\FormType;
use App\Modules\Evaluation\Enums\UsageDomain;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class EvaluationFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // route-level role middleware guards access
    }

    public function rules(): array
    {
        $types   = array_keys(FormType::options());
        $domains = array_keys(UsageDomain::options());
        $type = $this->input('type');
        $usesLevels = is_string($type) && FormType::tryFrom($type)?->usesLevels();
        $count = filter_var($this->input('levels_count'), FILTER_VALIDATE_INT);

        $rules = [
            'title'          => ['required', 'string', 'max:255'],
            'description'    => ['nullable', 'string'],
            'internal_notes' => ['nullable', 'string'],
            'type'           => ['required', Rule::in($types)],
            'usage_domain'   => ['required', Rule::in($domains)],
            // Phase E (#202) — shared evaluation mode flag
            'shared_mode'    => ['nullable', 'boolean'],
            'levels_count'   => [Rule::excludeIf(!$usesLevels), 'required', 'integer', 'min:2', 'max:10'],
            'start_date'     => ['nullable', 'date'],
            'close_date'     => ['nullable', 'date', 'after_or_equal:start_date'],
            'settings'       => ['nullable', 'array'],
        ];

        if ($usesLevels && $count >= 2 && $count <= 10) {
            $rules['level_labels'] = ['required', 'array', 'list', 'size:'.$count];
            $rules['level_percentages'] = ['required', 'array', 'list', 'size:'.$count];

            for ($i = 0; $i < $count; $i++) {
                $rules["level_labels.$i"] = ['required', 'string', 'max:100'];
                $rules["level_percentages.$i"] = ['required', 'numeric', 'between:0,100'];
            }
        }

        return $rules;
    }

    public function attributes(): array
    {
        return [
            'level_labels' => __('evaluation.form.fields.level_names'),
            'level_labels.*' => __('evaluation.form.fields.level_n', ['n' => ':position']),
            'level_percentages' => __('evaluation.form.fields.level_percentage'),
            'level_percentages.*' => __('evaluation.form.fields.level_percentage'),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            // Class-visit-only must align with the class_visit domain.
            if ($this->boolean('settings.class_visit_only')
                && $this->input('usage_domain') !== UsageDomain::ClassVisit->value) {
                $v->errors()->add('usage_domain', __('evaluation.form.errors.class_visit_mismatch'));
            }
        });
    }
}
