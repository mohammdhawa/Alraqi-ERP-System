<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Models;

use App\Modules\Announcements\Enums\AnnouncementAudience;
use App\Modules\Auth\Models\User;
use App\Modules\Departments\Models\Department;
use App\Shared\Models\Attachment;
use App\Shared\Traits\HasAuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * An announcement (documents design §12, D26): sent once by the system
 * administrator or the HR manager to a fixed set of recipients, who are told
 * by a notification. Never edited; deleting soft-deletes it with `deleted_by`.
 *
 * @property int $id
 * @property int $sender_id
 * @property string $title
 * @property string $body plain text, kept as typed
 * @property AnnouncementAudience $audience
 * @property int|null $unit_id the unit, for AnnouncementAudience::Unit only
 * @property int $recipients_count
 * @property int|null $deleted_by
 * @property Carbon $created_at
 * @property Carbon|null $deleted_at
 */
class Announcement extends Model
{
    use HasAuditLog;
    use SoftDeletes;

    protected $fillable = [
        'sender_id',
        'title',
        'body',
        'audience',
        'unit_id',
        'recipients_count',
        'deleted_by',
    ];

    protected function casts(): array
    {
        return [
            'sender_id'        => 'integer',
            'audience'         => AnnouncementAudience::class,
            'recipients_count' => 'integer',
        ];
    }

    public function sender(): BelongsTo
    {
        // A deleted account still sent it: its recipients keep reading it.
        return $this->belongsTo(User::class, 'sender_id')->withTrashed();
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'unit_id')->withTrashed();
    }

    public function recipients(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'announcement_recipients')
            ->using(AnnouncementRecipient::class)
            ->withPivot('read_at');
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable')->orderBy('id');
    }
}
