<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Approvals\Models\Approval;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\HR\Enums\EmployeeStatus;
use App\Modules\HR\Enums\SeparationReason;
use App\Modules\HR\Enums\SeparationStatus;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Services\SeparationClosing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Someone who leaves still has something of the company's (custody design §8). */
class LeavingWithCustodyTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at('2027-01-10 09:00');
        $this->began = null;
    }

    public function test_finance_is_told(): void
    {
        $gm = $this->gm();
        $finance = $this->finance();
        $holder = $this->leaver();
        $first = $this->signed($holder);
        $this->handed($holder);

        $this->record($holder, ['reason' => SeparationReason::Transfer->value, 'company' => 'شركة شقيقة', 'explanation' => 'تفصيل', 'note' => 'ملاحظة سرية']);
        $this->assertSame([['custody.leaver', "{$holder->full_name}، آخر يوم عمل: {$this->day(20)}. لديه غرضان."]], $this->custodyTold($finance));
        $row = DB::table('notifications')->where('user_id', $finance->id)->sole();
        $this->assertSame(['موظف لديه عهد يترك العمل', 'custody_handover', $first->id], [$row->title, $row->reference_type, (int) $row->reference_id]);
        foreach (['نقل', 'شركة شقيقة', 'تفصيل', 'ملاحظة سرية', 'separation'] as $secret) {
            $this->assertStringNotContainsString($secret, (string) json_encode($row, JSON_UNESCAPED_UNICODE));
        }

        $this->forget();
        $dead = $this->leaver();
        $this->signed($dead);
        $this->record($dead, ['reason' => SeparationReason::Death->value, 'last_day' => $this->day()]);
        $this->assertSame([['custody.leaver', "{$dead->full_name}، آخر يوم عمل: {$this->day()}. لديه غرض واحد."]], $this->custodyTold($finance));

        $this->forget();
        $this->record($this->leaver());
        $this->decideAs($gm);
        $this->assertSame([], $this->custodyTold($finance), 'who holds nothing');
    }

    public function test_only_once_it_is_approved(): void
    {
        $gm = $this->gm();
        $finance = $this->finance();
        $holder = $this->leaver();
        $this->signed($holder);

        $this->record($holder);
        $this->assertSame([], $this->custodyTold($finance));
        $this->decideAs($gm, 'reject', ['note' => 'لا']);
        $this->assertSame([], $this->custodyTold($finance));

        $this->record($holder);
        $this->postJson('/api/hr/separations/'.$holder->separations()->latest('id')->value('id').'/cancel', ['reason' => 'خطأ'])->assertOk();
        $this->assertSame([], $this->custodyTold($finance));
    }

    public function test_it_is_cancelled(): void
    {
        $finance = $this->finance();
        $holder = $this->leaver();
        $this->signed($holder);
        $record = $this->separationOf($holder, $this->day(20));

        $this->hr();
        $this->postJson("/api/hr/separations/{$record->id}/cancel", ['reason' => 'عدل عن الاستقالة'])->assertOk();
        $this->assertSame([['custody.leaver', "{$holder->full_name} يبقى على رأس عمله."]], $this->custodyTold($finance));
    }

    public function test_it_closes(): void
    {
        $finance = $this->finance();
        $holder = $this->leaver();
        $laptop = $this->signed($holder, item: $this->item(['name' => 'Dell 5420']));
        $car = $this->handed($holder, item: $this->item(['name' => 'Kia Rio']));
        $this->separationOf($holder, $this->day(-1));
        $this->postJson("/api/custody/handovers/{$car->id}/return", ['returned_on' => $this->day(), 'condition' => 2])->assertOk();

        app(SeparationClosing::class)->run(now());

        $record = $holder->separations()->sole();
        $this->assertSame(SeparationStatus::Closed, $record->status);
        $this->assertSame(['count' => 1, 'items' => [['name' => 'Dell 5420', 'signed' => true]]], $record->handover['custody']);
        $this->assertSame(1, $record->handover['to_settle']);
        $this->assertSame([['custody.leaver', "انتهت خدمة {$holder->full_name} وما زال لديه غرض واحد."]], $this->custodyTold($finance));
        $this->assertSame(ItemState::WithEmployee, $laptop->item->fresh()->state);
        $this->assertSame([$laptop->item_id], $this->getJson('/api/custody?tab=left')->json('data.*.id'));

        $this->hr();
        $this->getJson('/api/hr/separations?state=closed')->assertOk()->assertJsonPath('data.0.open.custody', 1);
        $record->update(['handover' => array_diff_key($record->handover, ['custody' => 1])]);   // closed before there was custody
        $this->getJson('/api/hr/separations?state=closed')->assertOk()->assertJsonPath('data.0.open.custody', null);
    }

    /** Approved after the last day, it closes at once: one message, not two. */
    public function test_approved_after_the_last_day(): void
    {
        $finance = $this->finance();
        $holder = $this->leaver();
        $this->signed($holder);

        $this->record($holder, ['reason' => SeparationReason::Death->value, 'last_day' => $this->day(-3)]);

        $this->assertSame(EmployeeStatus::Terminated, $holder->fresh()->status);
        $this->assertSame([['custody.leaver', "انتهت خدمة {$holder->full_name} وما زال لديه غرض واحد."]], $this->custodyTold($finance));
    }

    public function test_the_leaver_is_in_finance(): void
    {
        $colleague = $this->finance();
        $me = $this->finance();
        $this->signed($me->employee);

        $this->record($me->employee, ['reason' => SeparationReason::Death->value, 'last_day' => $this->day(5)]);
        $this->assertCount(1, $this->custodyTold($colleague));
        $this->assertSame([], $this->custodyTold($me));
    }

    public function test_afterwards(): void
    {
        $holder = $this->leaver();
        $returned = $this->handed($holder, ['handed_on' => $this->day(-9)]);
        $lost = $this->signed($holder, ['handed_on' => $this->day(-9)]);
        $this->leftOn($holder, $this->day(-1));
        $this->finance();

        $this->postJson("/api/custody/handovers/{$returned->id}/return", ['returned_on' => $this->day(), 'condition' => 2])->assertOk();
        $this->postJson("/api/custody/handovers/{$lost->id}/incidents", ['kind' => 1, 'happened_on' => $this->day(), 'details' => 'لم يُعِده', 'value' => 100])->assertCreated();
        $this->assertSame([HandoverStatus::Returned, HandoverStatus::Lost], [$returned->fresh()->status, $lost->fresh()->status]);
        $this->assertFalse($holder->user->is_active);
    }

    private function record(Employee $employee, array $with = []): void
    {
        $this->hr();
        $this->postJson("/api/hr/employees/{$employee->id}/separations", ['reason' => SeparationReason::Resignation->value, 'last_day' => $this->day(20), ...$with])->assertCreated();
    }

    private function decideAs($gm, string $how = 'approve', array $with = []): void
    {
        $approval = Approval::query()->latest('id')->first();
        Sanctum::actingAs($gm);
        $this->postJson("/api/approvals/{$approval->id}/steps/{$approval->steps->sole()->id}/{$how}", $with)->assertOk();
    }
}
