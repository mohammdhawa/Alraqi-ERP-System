<?php

declare(strict_types=1);

namespace Tests\Unit\HR;

use App\Modules\HR\Enums\ContractState;
use App\Modules\HR\Enums\EmploymentType;
use App\Modules\HR\Models\EmployeeContract;
use App\Modules\HR\Models\EmployeeSeparation;
use App\Modules\HR\Support\ContractHistory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** One person's contracts (contracts design §4.1, §5). */
class ContractHistoryTest extends TestCase
{
    private static int $id = 0;

    private function contract(string $from, ?string $to): EmployeeContract
    {
        return (new EmployeeContract)->forceFill(['id' => ++self::$id, 'kind' => $to === null ? 4 : 1, 'starts_on' => $from, 'ends_on' => $to]);
    }

    /** @return list<EmployeeSeparation> periods of work that are over */
    private function past(string ...$lastDays): array
    {
        return array_map(static fn (string $day): EmployeeSeparation => (new EmployeeSeparation)->forceFill(['last_day' => $day]), $lastDays);
    }

    public function test_a_contract_ends_on_its_date_or_the_day_before_the_next(): void
    {
        $history = new ContractHistory([
            $second = $this->contract('2027-05-11', '2027-08-11'),
            $first = $this->contract('2027-02-11', '2027-05-11'),
            $open = $this->contract('2027-07-01', null),
        ]);

        $this->assertSame([$first, $second, $open], $history->all());
        $this->assertSame($open, $history->last());
        $this->assertSame(['2027-05-10', '2027-06-30', null], array_map($history->endOf(...), $history->all()));
        $this->assertSame($first, $history->inForceOn('2027-05-10'));
        $this->assertSame($second, $history->inForceOn('2027-05-11'));
        $this->assertSame($open, $history->inForceOn('2030-01-01'));
        $this->assertNull($history->inForceOn('2027-02-10'));
    }

    public function test_a_gap_is_nobodys(): void
    {
        $history = new ContractHistory([$this->contract('2027-01-01', '2027-02-01'), $this->contract('2027-03-01', '2027-04-01')]);

        $this->assertSame(['2027-02-01', '2027-04-01'], array_map($history->endOf(...), $history->all()));
        $this->assertNull($history->inForceOn('2027-02-15'));
    }

    /** @param  list<array{0: string, 1: ?string}>  $contracts */
    #[DataProvider('states')]
    public function test_the_state(array $contracts, ?EmploymentType $type, ?ContractState $expected): void
    {
        $history = new ContractHistory(array_map(fn (array $dates): EmployeeContract => $this->contract(...$dates), $contracts));

        $this->assertSame($expected, $history->stateOn('2027-06-01', $type));
    }

    /** @return array<string, array{0: list<array{0: string, 1: ?string}>, 1: ?EmploymentType, 2: ?ContractState}> */
    public static function states(): array
    {
        $contracted = EmploymentType::Contracted;

        return [
            'none, contracted'            => [[], $contracted, ContractState::Missing],
            'none, tenured'               => [[], EmploymentType::Tenured, ContractState::Missing],
            'none, unknown type'          => [[], null, ContractState::Missing],
            'none, awaiting'              => [[], EmploymentType::AwaitingTenure, null],
            'none, collective'            => [[], EmploymentType::Collective, null],
            '61 days left'                => [[['2027-01-01', '2027-08-01']], $contracted, ContractState::Active],
            '60 days left'                => [[['2027-01-01', '2027-07-31']], $contracted, ContractState::Ending],
            'its last day'                => [[['2027-01-01', '2027-06-01']], $contracted, ContractState::Ending],
            'the day after'               => [[['2027-01-01', '2027-05-31']], $contracted, ContractState::Ended],
            'ended, renewal starts later' => [[['2027-01-01', '2027-05-31'], ['2027-06-10', '2027-12-10']], $contracted, ContractState::Upcoming],
            'ending, renewal recorded'    => [[['2027-01-01', '2027-06-15'], ['2027-06-15', '2027-12-15']], $contracted, ContractState::Active],
            'only one, not started'       => [[['2027-07-01', '2027-12-01']], $contracted, ContractState::Upcoming],
            'open, tenured'               => [[['2020-01-01', null]], EmploymentType::Tenured, ContractState::Active],
            'open, contracted'            => [[['2020-01-01', null]], $contracted, ContractState::Missing],
            'ended, collective'           => [[['2027-01-01', '2027-05-31']], EmploymentType::Collective, ContractState::Ended],
        ];
    }

    public function test_only_a_contracted_persons_last_contract_needs_an_end(): void
    {
        $open = new ContractHistory([$this->contract('2020-01-01', null)]);
        $since = new ContractHistory([$this->contract('2020-01-01', null), $this->contract('2027-01-01', '2027-12-01')]);

        $this->assertTrue($open->lacksEndFor(EmploymentType::Contracted));
        $this->assertFalse($open->lacksEndFor(EmploymentType::Tenured));
        $this->assertFalse($open->lacksEndFor(null));
        $this->assertFalse($since->lacksEndFor(EmploymentType::Contracted));
        $this->assertFalse((new ContractHistory([]))->lacksEndFor(EmploymentType::Contracted));
    }

    public function test_what_a_change_shortens(): void
    {
        $running = $this->contract('2027-01-01', '2027-06-30');
        $before = new ContractHistory([$running]);

        $renewed = new ContractHistory([$running, $this->contract('2027-06-30', '2027-12-30')]);
        $this->assertSame([], $renewed->shortenedFrom($before));   // one day: an ordinary renewal

        $early = new ContractHistory([$running, $this->contract('2027-03-15', null)]);
        $this->assertSame([['contract' => $running, 'from' => '2027-06-30', 'to' => '2027-03-14']], $early->shortenedFrom($before));

        $older = $this->contract('2026-06-01', '2027-02-01');      // entered late, runs into the next
        $this->assertSame(
            [['contract' => $older, 'from' => '2027-02-01', 'to' => '2026-12-31']],
            (new ContractHistory([$older, $running]))->shortenedFrom($before),
        );

        $open = $this->contract('2020-01-01', null);
        $this->assertSame(
            [['contract' => $open, 'from' => null, 'to' => '2026-12-31']],
            (new ContractHistory([$open, $running]))->shortenedFrom(new ContractHistory([$open])),
        );
    }

    /** A shorter last day typed on the contract itself is what was meant, not something to confirm. */
    public function test_a_last_day_corrected_is_not_a_shortening(): void
    {
        $was = $this->contract('2027-01-01', '2027-06-30');
        $now = (clone $was)->forceFill(['ends_on' => '2027-03-30']);

        $this->assertSame([], (new ContractHistory([$now]))->shortenedFrom(new ContractHistory([$was])));
    }

    /** Their service ended on 2027-03-31 and they came back (end-of-service design §10). */
    public function test_the_period_ends_its_contracts(): void
    {
        $history = new ContractHistory([
            $early = $this->contract('2026-01-01', '2026-06-30'),
            $late = $this->contract('2027-01-01', '2027-12-31'),
            $new = $this->contract('2027-05-10', '2028-05-09'),
        ], $this->past('2027-03-31'));

        $this->assertSame(['2026-06-30', '2027-03-31', '2028-05-09'], array_map($history->endOf(...), $history->all()));
        $this->assertSame($late, $history->inForceOn('2027-03-31'));
        $this->assertNull($history->inForceOn('2027-04-01'));
        $this->assertSame($new, $history->inForceOn('2027-05-10'));
        $this->assertNotSame($early, $history->last());

        $open = new ContractHistory([$this->contract('2020-01-01', null)], $this->past('2027-03-31', '2028-01-31'));
        $this->assertSame('2027-03-31', $open->endOf($open->all()[0]));
        $this->assertNull($open->inForceOn('2027-06-01'));
    }

    public function test_only_contracts_since_the_return_count(): void
    {
        $old = $this->contract('2020-01-01', null);
        $history = new ContractHistory([$old], $this->past('2027-03-31'));

        $this->assertNull($history->last());
        $this->assertFalse($history->lacksEndFor(EmploymentType::Contracted));
        $this->assertSame(ContractState::Missing, $history->stateOn('2027-06-01', EmploymentType::Contracted));
        $this->assertNull($history->stateOn('2027-06-01', EmploymentType::Collective));

        $since = $history->with([$old, $new = $this->contract('2027-05-10', '2028-05-09')]);
        $this->assertSame($new, $since->last());
        $this->assertSame(ContractState::Active, $since->stateOn('2027-06-01', EmploymentType::Contracted));
    }

    public function test_an_old_contract_may_still_be_entered(): void
    {
        $before = new ContractHistory([$new = $this->contract('2027-05-10', '2028-05-09')], $this->past('2027-03-31'));

        foreach (['2027-12-31', null] as $signed) {
            $this->assertSame([], $before->with([$new, $this->contract('2027-01-01', $signed)])->shortenedFrom($before));
        }

        // Within the old period one still shortens another, from the day that period would have ended it.
        $first = new ContractHistory([$one = $this->contract('2026-01-01', null)], $this->past('2027-03-31'));
        $this->assertSame(
            [['contract' => $one, 'from' => '2027-03-31', 'to' => '2026-12-31']],
            $first->with([$one, $this->contract('2027-01-01', null)])->shortenedFrom($first),
        );
    }
}
