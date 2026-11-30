<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;

/**
 * One recipient of an announcement, fixed when it was sent, and when they
 * first opened it. Written in bulk by the sending, never one model at a time,
 * so it is not audited (plan call 3): the announcement itself is.
 *
 * @property int $announcement_id
 * @property int $user_id
 * @property Carbon|null $read_at
 */
class AnnouncementRecipient extends Pivot
{
    protected $table = 'announcement_recipients';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }
}
