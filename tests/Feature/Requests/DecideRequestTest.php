<?php

declare(strict_types=1);

namespace Tests\Feature\Requests;

use App\Modules\Auth\Models\Notification;
use App\Modules\HR\Models\Employee;
use App\Modules\Requests\Enums\RequestKind;
use App\Modules\Requests\Enums\RequestStatus;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Shared\Support\NotificationEventCatalogue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DecideRequestTest extends TestCase
{
    use RefreshDatabase;
    use RequestFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company();
    }

    /** @return list<array{string, string, string|null}> what the employee was told, oldest first */
    private function told(): array
    {
        return Notification::query()->where('user_id', $this->accountOf($this->staff)->id)->orderBy('id')->get()
            ->map(static fn (Notification $one): array => [$one->type, $one->title, $one->body])->all();
    }

    private function withdraw(AdministrativeRequest $request): TestResponse
    {
        $this->as($request->employee);

        return $this->postJson("/api/approvals/{$request->approval->id}/withdraw");
    }

    public function test_the_employee_hears_the_answer(): void
    {
        $request = $this->sent();

        $this->decide($request, $this->manager, true, 'موافق')->assertOk();
        $this->assertSame([RequestStatus::Pending, null, []], [$request->refresh()->status, $request->decided_at, $this->told()]);

        $this->decide($request, $this->hrManager, true, 'راجع مكتبنا غداً')->assertOk();
        $this->assertSame(RequestStatus::Approved, $request->refresh()->status);
        $this->assertNotNull($request->decided_at);
        $this->assertSame([['request.approved', 'تمت الموافقة على طلبك', 'طلب عام. راجع مكتبنا غداً']], $this->told());
        $notice = Notification::query()->where('type', NotificationEventCatalogue::REQUEST_APPROVED)->sole();
        $this->assertSame(['administrative_request', $request->id], [$notice->reference_type, (int) $notice->reference_id]);

        Notification::query()->delete();
        $this->decide($plain = $this->sent(), $this->manager, true, 'لا مانع')->assertOk();
        $this->decide($plain, $this->hrManager, true)->assertOk();
        $this->assertSame([['request.approved', 'تمت الموافقة على طلبك', 'طلب عام.']], $this->told());

        foreach ([[$this->manager], [$this->manager, $this->hrManager]] as $deciders) {
            Notification::query()->delete();
            $refused = $this->sent();
            foreach ($deciders as $n => $by) {
                $last = $n === count($deciders) - 1;
                $this->decide($refused, $by, ! $last, $last ? 'لا يتوفر حالياً' : null)->assertOk();
            }
            $this->assertSame(RequestStatus::Rejected, $refused->refresh()->status);
            $this->assertNotNull($refused->decided_at);
            $this->assertSame([['request.rejected', 'رُفض طلبك', 'طلب عام: لا يتوفر حالياً']], $this->told());
        }
    }

    public function test_a_refusal_says_why(): void
    {
        $request = $this->sent();

        $this->decide($request, $this->manager, false)->assertUnprocessable()->assertJsonValidationErrors(['note' => 'اكتب سبب الرفض.']);
        $this->assertSame(RequestStatus::Pending, $request->refresh()->status);
        $this->assertSame(1, $request->approval->currentOrder());
    }

    public function test_withdrawing(): void
    {
        $request = $this->sent();
        Notification::query()->delete();
        $this->withdraw($request)->assertOk();
        $this->assertSame(RequestStatus::Withdrawn, $request->refresh()->status);
        $this->assertNotNull($request->decided_at);
        $this->assertSame(0, Notification::count());

        $second = $this->sent();
        $this->decide($second, $this->manager, true)->assertOk();
        $this->withdraw($second)->assertUnprocessable()->assertJsonPath('message', 'لا يمكن سحب الطلب بعد أن اتُّخذ فيه قرار.');
        $this->assertSame(RequestStatus::Pending, $second->refresh()->status);
    }

    public function test_whom_hrs_step_goes_to(): void
    {
        $other = $this->employee($this->unit);
        $give = function (AdministrativeRequest $request, int $order, Employee $to): TestResponse {
            $this->actingAsAdmin();

            return $this->give($request, $order, $to);
        };
        $refusal = 'خطوة الموارد البشرية لا تُسند إلا إلى مدير الموارد البشرية أو المدير العام.';

        $request = $this->sent();
        $give($request, 2, $other)->assertUnprocessable()->assertJsonPath('message', $refusal);
        $give($this->sent(null, $this->typeOf(RequestKind::DataChange), ['changes' => ['phone' => '0944000111']]), 1, $other)->assertUnprocessable()->assertJsonPath('message', $refusal);
        $give($request, 1, $other)->assertOk();

        $give($request, 2, $this->gm)->assertOk();
        $this->hrUnit->update(['manager_id' => ($next = $this->employee($this->hrUnit))->id]);
        $give($request, 2, $this->hrManager)->assertUnprocessable()->assertJsonPath('message', $refusal);
        $give($request, 2, $next)->assertOk();

        // What HR adds prints nothing and writes nothing.
        $give($this->sent(null, $this->addedType()), 1, $other)->assertOk();
    }

    /** When HR's step was skipped, whoever is left decides in its place, and nobody picks another. */
    public function test_whom_the_step_in_hrs_place_goes_to(): void
    {
        $clerk = $this->employee($this->hrUnit);
        $refusal = 'هذه الخطوة تحلّ محل خطوة الموارد البشرية، فلا تُسند إلا إلى مدير الموارد البشرية أو المدير العام.';
        $change = $this->sent($this->hrManager, $this->typeOf(RequestKind::DataChange), ['changes' => ['sons_count' => 9]]);
        $general = $this->sent($this->hrManager);
        $ofTheClerk = $this->sent($clerk);

        // The HR manager, holding the permission: least of all for their own.
        $role = $this->actingAsUserWithPermissions(['approvals.reassign'])->roles()->sole();
        $this->accountOf($this->hrManager)->roles()->attach($role->id);
        $this->as($this->hrManager);
        $this->give($change, 1, $clerk)->assertUnprocessable()->assertJsonPath('message', $refusal);
        $this->give($general, 1, $clerk)->assertUnprocessable()->assertJsonPath('message', $refusal);
        $this->give($ofTheClerk, 1, $this->staff)->assertUnprocessable()->assertJsonPath('message', $refusal);
        $this->give($ofTheClerk, 1, $this->gm)->assertOk();

        // A new المدير العام takes it over.
        $next = $this->employee($this->gm->department);
        $this->gm->department->update(['manager_id' => $next->id]);
        $this->give($change, 1, $next)->assertOk();
        $this->give($general, 1, $next)->assertOk();
    }

    private function give(AdministrativeRequest $request, int $order, Employee $to): TestResponse
    {
        $approval = $request->approval()->sole();
        $step = $approval->steps()->where('step_order', $order)->sole();

        return $this->patchJson("/api/approvals/{$approval->id}/steps/{$step->id}/assignee", ['employee_id' => $to->id, 'reason' => 'في إجازة طويلة']);
    }
}
