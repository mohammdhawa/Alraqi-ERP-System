<?php

declare(strict_types=1);

namespace App\Modules\Performance\Enums;

/** The two parts an evaluation is entered in, each by its own party (evaluation design §9.1). */
enum EvaluationPart: int
{
    case Manager = 1;
    case Hr = 2;

    /** As the routes name it. */
    public function key(): string
    {
        return match ($this) {
            self::Manager => 'manager',
            self::Hr      => 'hr',
        };
    }

    public static function fromKey(string $key): self
    {
        return $key === 'hr' ? self::Hr : self::Manager;
    }

    public function label(): string
    {
        return match ($this) {
            self::Manager => 'جزء المدير',
            self::Hr      => 'جزء الموارد البشرية',
        };
    }
}
