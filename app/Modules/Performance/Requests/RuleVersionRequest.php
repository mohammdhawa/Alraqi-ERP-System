<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Performance\Models\PerformanceRuleVersion;
use App\Modules\Performance\Support\PerformanceRules;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** The whole set of rules from a quarter on; editing keeps the quarter. */
class RuleVersionRequest extends FormRequest
{
    use NamesAQuarter;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = ($this->isMethod('POST') ? $this->quarterRules() : []) + ['rules' => ['required', 'array']];

        foreach (['absences' => 'between:0,92', 'lateness' => 'between:0,92', 'tasks' => 'between:1,100'] as $name => $range) {
            $rules["rules.{$name}"] = ['required', 'array:5,4,3,2'];
            foreach ([5, 4, 3, 2] as $score) {
                $rules["rules.{$name}.{$score}"] = ['required', 'integer', $range];
            }
        }
        foreach (['min_day_share', 'min_weight_share'] as $name) {
            $rules["rules.{$name}"] = ['required', 'integer', 'between:1,100'];
        }
        foreach (['entry_days', 'review_days', 'review_request_days'] as $name) {
            $rules["rules.{$name}"] = ['required', 'integer', 'between:1,60'];
        }

        return $rules;
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $errors = $validator->errors();

            if ($this->isMethod('POST') && $this->quarterIsValid($validator)
                && PerformanceRuleVersion::query()->whereDate('effective_from', $this->quarter()->startsOn())->exists()) {
                $errors->add('quarter', 'توجد نسخة تسري من هذا الربع.');
            }

            if ($errors->has('rules') || $errors->has('rules.*')) {
                return;
            }

            $rules = $this->performanceRules();
            foreach (['absences' => $rules->absences, 'lateness' => $rules->lateness] as $name => $limits) {
                if (! $this->rises($limits)) {
                    $errors->add("rules.{$name}", 'كل درجة أدنى تحتاج حداً أعلى من التي فوقها.');
                }
            }
            if (! $this->rises(array_map(static fn (int $share): int => -$share, $rules->tasks))) {
                $errors->add('rules.tasks', 'كل درجة أدنى تحتاج نسبة أقل من التي فوقها.');
            }
        }];
    }

    public function performanceRules(): PerformanceRules
    {
        return PerformanceRules::fromArray($this->input('rules'));
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'year'                      => 'السنة',
            'quarter'                   => 'الربع',
            'rules'                     => 'القواعد',
            'rules.absences'            => 'حدود الغياب',
            'rules.absences.*'          => 'حد الغياب',
            'rules.lateness'            => 'حدود التأخر والانصراف المبكر',
            'rules.lateness.*'          => 'حد التأخر والانصراف المبكر',
            'rules.tasks'               => 'نسب إنجاز المهام',
            'rules.tasks.*'             => 'نسبة إنجاز المهام',
            'rules.min_day_share'       => 'الحد الأدنى لأيام العمل',
            'rules.min_weight_share'    => 'الحد الأدنى للأوزان المُقيَّمة',
            'rules.entry_days'          => 'مهلة الإدخال',
            'rules.review_days'         => 'مهلة المراجعة',
            'rules.review_request_days' => 'مهلة طلب المراجعة',
        ];
    }

    /** @param  array<int, int>  $values  best score first */
    private function rises(array $values): bool
    {
        $values = array_values($values);
        for ($i = 1; $i < count($values); $i++) {
            if ($values[$i] <= $values[$i - 1]) {
                return false;
            }
        }

        return true;
    }
}
