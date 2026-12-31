<?php

declare(strict_types=1);

namespace Tests\Feature\Requests;

use App\Modules\HR\Models\Employee;
use App\Modules\Requests\Enums\RequestKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Who is asked, for one type and one person (administrative requests design §4). */
class RequestRouteTest extends TestCase
{
    use RefreshDatabase;
    use RequestFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company();
    }

    public function test_nobody_decides_their_own(): void
    {
        $change = ['changes' => ['phone' => '0944000111']];
        $text = ['text' => 'نص الطلب'];
        $own = $this->addedType(['route' => [['unit' => $this->unit->id]]]);
        $top = $this->addedType(['route' => [['unit' => $this->gm->department_id]]]);

        // Who is asked, in order, the skipped left out.
        foreach ([
            'staff, general'         => [$this->staff, $this->typeOf(RequestKind::General), $text, [$this->manager, $this->hrManager]],
            'staff, change'          => [$this->staff, $this->typeOf(RequestKind::DataChange), $change, [$this->hrManager]],
            'HR manager, change'     => [$this->hrManager, $this->typeOf(RequestKind::DataChange), $change, [$this->gm]],
            'HR manager, general'    => [$this->hrManager, $this->typeOf(RequestKind::General), $text, [$this->gm]],
            'general manager, change' => [$this->gm, $this->typeOf(RequestKind::DataChange), $change, [$this->hrManager]],
            'general manager, general' => [$this->gm, $this->typeOf(RequestKind::General), $text, [$this->hrManager]],
            'general manager, his unit' => [$this->gm, $top, $text, [$this->hrManager]],
            'a manager, his own unit' => [$this->manager, $own, $text, [$this->gm]],
        ] as $case => [$from, $type, $body, $asked]) {
            $this->assertSame(
                array_map(static fn (Employee $one): int => $one->id, $asked),
                $this->sent($from, $type, $body)->approval->steps->filter->isPending()->map(static fn ($step): int => (int) $step->approver_id)->values()->all(),
                $case,
            );
        }
    }

    public function test_an_added_type_asks_whom_it_names_in_order(): void
    {
        $other = $this->hrUnit->replicate(['code'])->fill(['name' => 'المالية', 'code' => null, 'manager_id' => null]);
        $other->save();
        $treasurer = $this->employee($other);
        $other->update(['manager_id' => $treasurer->id]);

        $steps = $this->sent($this->staff, $this->addedType(['route' => [['unit' => $other->id], 'manager', 'hr']]))->approval->steps;

        $this->assertSame([$treasurer->id, $this->manager->id, $this->hrManager->id], $steps->map(static fn ($step): int => (int) $step->approver_id)->all());
        $this->assertSame([1, 2, 3], $steps->pluck('step_order')->all());
    }
}
