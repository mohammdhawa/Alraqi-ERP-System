<?php

declare(strict_types=1);

namespace Tests\Unit\HR;

use App\Modules\HR\Enums\ContractKind;
use App\Modules\HR\Enums\ContractState;
use App\Modules\HR\Enums\RenewalAdvice;
use PHPUnit\Framework\TestCase;

/** What each kind of contract asks for (contracts design §4). */
class ContractKindTest extends TestCase
{
    public function test_the_kinds(): void
    {
        $this->assertSame([
            ['value' => 1, 'label' => 'قصير', 'ends_on' => 'required', 'proposed_months' => 3],
            ['value' => 2, 'label' => 'طويل', 'ends_on' => 'required', 'proposed_months' => 12],
            ['value' => 3, 'label' => 'نقل', 'ends_on' => 'optional', 'proposed_months' => null],
            ['value' => 4, 'label' => 'مفتوح', 'ends_on' => 'none', 'proposed_months' => null],
        ], array_map(static fn (ContractKind $kind): array => $kind->describe(), ContractKind::cases()));

        $this->assertSame(['value' => 3, 'label' => 'نقل'], ContractKind::Transfer->toArray());
    }

    public function test_the_words_of_a_state_and_an_opinion(): void
    {
        $this->assertSame([
            'active' => 'سارٍ', 'ending' => 'ينتهي قريباً', 'ended' => 'عقده منتهٍ', 'upcoming' => 'لم يبدأ بعد', 'missing' => 'بلا عقد',
        ], array_column(array_map(static fn (ContractState $state): array => $state->toArray(), ContractState::cases()), 'label', 'value'));

        $this->assertSame([1 => 'أنصح بالتجديد', 2 => 'لا أنصح بالتجديد'],
            array_column(array_map(static fn (RenewalAdvice $advice): array => $advice->toArray(), RenewalAdvice::cases()), 'label', 'value'));
    }
}
