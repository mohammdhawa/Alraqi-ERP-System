<?php

declare(strict_types=1);

namespace App\Modules\HR\Requests;

use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Services\EmployeeSeparations;
use App\Modules\HR\Support\SeparationDetails;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Until it is closed the unit's choice alone may change; afterwards what was
 * said of it may be corrected, and what is not sent stays as it is
 * (end-of-service design §4.2, §5).
 */
class UpdateSeparationRequest extends FormRequest
{
    private const UNIT = ['next_manager_id', 'leave_vacant'];

    private const DETAILS = ['reason', 'company', 'explanation', 'last_day', 'note'];

    public function authorize(EmployeeSeparations $separations): bool
    {
        // Before anything sent is judged: whose record it is decides what they learn.
        $separations->reach($this->separation(), $this->user());
        $separations->refuseEnded($this->separation());

        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return $this->corrects() ? SeparationRules::details($this->input('reason')) : SeparationRules::unit();
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $allowed = $this->corrects() ? self::DETAILS : self::UNIT;
            foreach (array_diff($this->sent, $allowed) as $key) {
                $validator->errors()->add((string) $key, 'لا يُعدَّل هذا الحقل هنا.');
            }
        }];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return SeparationRules::messages();
    }

    public function separation(): EmployeeSeparation
    {
        return $this->route('separation');
    }

    /** Whether it is closed, so that this is a correction. */
    public function corrects(): bool
    {
        return $this->separation()->status === SeparationStatus::Closed;
    }

    /** @return array<string, mixed> what was sent, without the stored values it was judged with */
    public function changes(): array
    {
        return array_intersect_key($this->validated(), array_flip($this->sent));
    }

    /** @var list<string> the keys that came, before the stored ones are filled in */
    private array $sent = [];

    protected function prepareForValidation(): void
    {
        $this->sent = array_map(strval(...), array_keys($this->all()));

        if ($this->corrects()) {
            $this->mergeIfMissing(SeparationDetails::stored($this->separation()));
        }
    }
}
