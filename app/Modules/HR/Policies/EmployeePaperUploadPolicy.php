<?php

declare(strict_types=1);

namespace App\Modules\HR\Policies;

use App\Modules\Auth\Models\User;
use App\Modules\HR\Models\EmployeePaperUpload;
use App\Shared\Support\OutOfScope;
use Illuminate\Auth\Access\Response;

/**
 * A paper an employee sent lies in a reviewer's scope as its sender does, by
 * their unit today (employee file design §5). The type's gate and the rule
 * that nobody decides their own are `PaperUploads`'s: they hold for an
 * administrator too.
 */
class EmployeePaperUploadPolicy
{
    public function review(User $user, EmployeePaperUpload $upload): Response
    {
        return $upload->employee === null
            ? OutOfScope::deny()
            : (new EmployeePolicy)->managePapers($user, $upload->employee);
    }
}
