<?php

declare(strict_types=1);

namespace Tests\Unit\HR;

use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Enums\SeparationStatus;
use PHPUnit\Framework\TestCase;

/** Why someone leaves and what each reason asks (end-of-service design §4.1, §4.2). */
class SeparationReasonTest extends TestCase
{
    public function test_the_reasons(): void
    {
        $row = static fn (int $value, string $label, ?string $asks, bool $approval): array => ['value' => $value, 'label' => $label, 'asks' => $asks, 'needs_approval' => $approval];

        $this->assertSame([
            $row(1, 'استقالة', null, true),
            $row(2, 'إنهاء من الشركة', null, true),
            $row(3, 'انتهاء عقد', null, true),
            $row(4, 'نقل إلى شركة شقيقة', 'company', false),
            $row(5, 'تقاعد', null, true),
            $row(6, 'وفاة', null, false),
            $row(7, 'أخرى', 'explanation', true),
        ], array_map(static fn (SeparationReason $reason): array => $reason->describe(), SeparationReason::cases()));
    }

    public function test_the_states(): void
    {
        $this->assertSame([1 => 'بانتظار الاعتماد', 2 => 'معتمد', 3 => 'مغلق', 4 => 'مرفوض', 5 => 'ملغى'],
            array_column(array_map(static fn (SeparationStatus $status): array => $status->toArray(), SeparationStatus::cases()), 'label', 'value'));
        $this->assertSame([SeparationStatus::Pending, SeparationStatus::Approved],
            array_values(array_filter(SeparationStatus::cases(), static fn (SeparationStatus $status): bool => $status->isOpen())));
    }
}
