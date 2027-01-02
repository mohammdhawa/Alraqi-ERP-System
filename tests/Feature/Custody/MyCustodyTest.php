<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\IncidentKind;
use App\Modules\Custody\Enums\ItemCondition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** What an employee sees of their own custody (custody design §9, §12). */
class MyCustodyTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    public function test_what_i_see(): void
    {
        $me = $this->leaver();
        $waiting = $this->handed($me, ['extras' => 'الشاحن'], $this->item(['note' => 'سرّ', 'value' => '777.25']));
        $objected = $this->handed($me, ['status' => HandoverStatus::Objected, 'objection' => 'الرقم خطأ']);
        $current = $this->signed($me, ['handed_on' => null]);
        $returned = $this->signed($me, [
            'status' => HandoverStatus::Returned, 'returned_on' => $this->day(-4),
            'return_condition' => ItemCondition::Flawed, 'return_defects' => 'خدش', 'return_note' => 'سرّ',
        ]);
        $lost = $this->signed($me, ['status' => HandoverStatus::Lost]);
        $this->incident($lost, ['kind' => IncidentKind::Lost, 'no_deduction_reason' => 'سرّ', 'details' => 'في الطريق']);
        $this->handed($me, ['status' => HandoverStatus::Cancelled]);
        $this->handed($this->leaver());

        Sanctum::actingAs($me->user);
        $answer = $this->getJson('/api/me/custody')->assertOk()
            ->assertJsonPath('data.statement', 'استلمت ما يلي، وهو في عهدتي حتى أعيده.')
            ->assertJsonPath('data.waiting.*.id', [$waiting->id, $objected->id])
            ->assertJsonPath('data.waiting.0.extras', 'الشاحن')
            ->assertJsonPath('data.waiting.0.type', 'حاسوب')
            ->assertJsonPath('data.waiting.1.objection', 'الرقم خطأ')
            ->assertJsonPath('data.waiting.1.state.label', 'معترض عليها')
            ->assertJsonPath('data.current.*.id', [$current->id])
            ->assertJsonPath('data.current.0.handed_on', null)
            ->assertJsonPath('data.past.*.id', [$lost->id, $returned->id])
            ->assertJsonPath('data.past.1.return_condition', 'فيه عيوب')
            ->assertJsonPath('data.past.1.return_defects', 'خدش')
            ->assertJsonPath('data.past.0.incidents.0.kind', 'فُقدت')
            ->assertJsonPath('data.past.0.incidents.0.details', 'في الطريق')
            ->assertJsonPath('data.past.0.incidents.0.deduction', null);

        $body = json_encode($answer->json(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('سرّ', $body);
        $this->assertStringNotContainsString('777.25', $body);
    }

    public function test_a_deduction_is_there_once_it_was_approved(): void
    {
        $me = $this->leaver();
        $seen = function (DeductionStatus $status, array $with = []) use ($me): mixed {
            $incident = $this->incident($this->signed($me));
            $this->deduction($incident, $status, ['amount' => '317.25', ...$with]);
            Sanctum::actingAs($me->user);

            return collect($this->getJson('/api/me/custody')->json('data.current'))->last()['incidents'][0]['deduction'];
        };

        $this->assertNull($seen(DeductionStatus::Waiting));
        $this->assertNull($seen(DeductionStatus::Rejected));
        $this->assertNull($seen(DeductionStatus::Cancelled));
        $this->assertSame(['amount' => '317.25', 'state' => ['value' => 2, 'label' => 'معتمد'], 'taken_on' => null], $seen(DeductionStatus::Approved));
        $this->assertSame($this->day(), $seen(DeductionStatus::Taken, ['taken_on' => $this->day()])['taken_on']);
        $this->assertSame('ملغى', $seen(DeductionStatus::Cancelled, ['approved_at' => now()])['state']['label']);
    }

    public function test_the_queries_do_not_grow(): void
    {
        $me = $this->leaver();
        $count = function () use ($me): int {
            Sanctum::actingAs($me->user);
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->getJson('/api/me/custody')->assertOk();

            return count(DB::getQueryLog());
        };
        foreach (range(1, 3) as $ignored) {
            $this->deduction($this->incident($this->signed($me)), DeductionStatus::Approved);
        }
        $few = $count();
        foreach (range(1, 6) as $ignored) {
            $this->deduction($this->incident($this->signed($me)), DeductionStatus::Approved);
        }

        $this->assertSame($few, $count());
    }
}
