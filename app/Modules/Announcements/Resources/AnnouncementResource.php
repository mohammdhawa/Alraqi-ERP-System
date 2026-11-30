<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Resources;

use App\Modules\Announcements\Models\Announcement;
use App\Modules\Auth\Models\User;
use App\Shared\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * An announcement as its sender and its recipients see it (documents design
 * §12). `can.delete` is the sender's or the system administrator's.
 *
 * @mixin Announcement
 */
class AnnouncementResource extends JsonResource
{
    /** The relations every response reads; eager-load them for a list. */
    public const RELATIONS = ['sender.employee', 'unit', 'attachments'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var User|null $user */
        $user = $request->user();

        return [
            'id'       => $this->id,
            'title'    => $this->title,
            'body'     => $this->body,
            'audience' => ['value' => $this->audience->value, 'label' => $this->audience->label()],
            'unit'     => $this->unit === null ? null : ['id' => $this->unit->id, 'name' => $this->unit->name],
            'sender'   => [
                'id'   => $this->sender->id,
                'name' => $this->sender->employee?->full_name ?? $this->sender->email,
            ],
            'recipients_count' => $this->recipients_count,
            'created_at'       => $this->created_at?->toIso8601String(),
            'attachments'      => $this->attachments->map(static fn (Attachment $attachment): array => [
                'id'            => $attachment->id,
                'original_name' => $attachment->original_name,
                'mime_type'     => $attachment->mime_type,
                'size'          => $attachment->size,
                'is_image'      => str_starts_with((string) $attachment->mime_type, 'image/'),
            ])->values()->all(),
            // The caller's own first open, on the recipient's side only.
            'read_at' => $this->when(
                array_key_exists('my_read_at', $this->resource->getAttributes()),
                fn (): ?string => $this->my_read_at === null ? null : Carbon::parse($this->my_read_at)->toIso8601String(),
            ),
            'can' => [
                // As the delete route decides: a sender now, and its own or any.
                'delete' => $user !== null
                    && self::canSend($request, $user)
                    && ($user->isSuperAdmin() || (int) $user->getKey() === $this->sender_id),
            ],
        ];
    }

    /** The sender gate, asked once per request however long the list. */
    private static function canSend(Request $request, User $user): bool
    {
        $key = 'announcements.can_send.'.$user->getKey();

        if (! $request->attributes->has($key)) {
            $request->attributes->set($key, Gate::forUser($user)->allows('announcements.send'));
        }

        return (bool) $request->attributes->get($key);
    }
}
