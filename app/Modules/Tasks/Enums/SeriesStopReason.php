<?php

declare(strict_types=1);

namespace App\Modules\Tasks\Enums;

/** Why a series stopped itself (tasks design §8; plan E4). A manual stop has none. */
enum SeriesStopReason: string
{
    case AssigneeLeft = 'assignee_left';
    case AssignerCannotAssign = 'assigner_cannot_assign';

    public function label(): string
    {
        return match ($this) {
            self::AssigneeLeft => 'انتهت خدمة المنفّذ',
            self::AssignerCannotAssign => 'لم يعد المُسند مديراً للمنفّذ',
        };
    }
}
