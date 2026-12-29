<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Resources;

use App\Modules\HR\Resources\EmployeeStub;
use App\Modules\Tasks\Models\TaskComment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One comment of a task's thread (§5.5). Load `author` and `attachments`.
 *
 * @mixin TaskComment
 */
class TaskCommentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var TaskComment $comment */
        $comment = $this->resource;

        return [
            'id'          => $comment->id,
            'author'      => EmployeeStub::from($comment->author),
            'body'        => $comment->body,
            'attachments' => TaskResource::files($comment->attachments, (int) $comment->task_id),
            'created_at'  => $comment->created_at?->toIso8601String(),
        ];
    }
}
