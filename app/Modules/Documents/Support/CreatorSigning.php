<?php

declare(strict_types=1);

namespace App\Modules\Documents\Support;

use App\Modules\Departments\Models\Department;
use App\Modules\Documents\Enums\Confirmation;
use App\Modules\Documents\Models\EmployeeSignature;
use App\Modules\Documents\Models\UnitStamp;
use App\Modules\HR\Models\Employee;

/**
 * The creator's card when they sign first while sending (owner, 2026-12-03):
 * what `ApprovalCards::check()` found before anything was written.
 */
final readonly class CreatorSigning
{
    public function __construct(
        public Employee $creator,
        public Department $unit,
        public UnitStamp $stamp,
        public EmployeeSignature $signature,
        public Confirmation $confirmation,
    ) {}
}
