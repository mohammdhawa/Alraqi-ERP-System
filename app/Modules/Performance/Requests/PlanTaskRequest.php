<?php

declare(strict_types=1);

namespace App\Modules\Performance\Requests;

use App\Modules\Tasks\Requests\StoreTaskRequest;

/** A task of an improvement plan: any other task's form, without whom it is for. */
class PlanTaskRequest extends StoreTaskRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['assignee_id']);

        return $rules;
    }
}
