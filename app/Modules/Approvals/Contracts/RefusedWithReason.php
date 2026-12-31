<?php

declare(strict_types=1);

namespace App\Modules\Approvals\Contracts;

/** What an approvable subject implements when a refusal of it must say why; the engine leaves the note optional otherwise. */
interface RefusedWithReason {}
