<?php

declare(strict_types=1);

namespace Tests\Feature\Custody;

use App\Modules\Approvals\Models\Approval;
use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\IncidentKind;
use App\Modules\Custody\Models\CustodyDeduction;
use App\Modules\Custody\Models\CustodyIncident;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Nobody learns of a deduction on them before it is approved (custody design §9; plan K11). */
class CustodyPrivacyTest extends TestCase
{
    use CustodyFixtures;
    use RefreshDatabase;

    private const READS_ALL = ['custody.view', 'approvals.view', 'approvals.reassign', 'auth.audit.view', 'auth.audit.viewValues', 'hr.employees.view'];

    public function test_nothing_tells_them_before_it_is_approved(): void
    {
        $this->assertTellsNothing($this->finance(self::READS_ALL));
    }

    public function test_the_administrator_is_no_exception(): void
    {
        $this->assertTellsNothing($this->administrator());
    }

    public function test_once_approved_they_see_it(): void
    {
        $gm = $this->gm();
        $me = $this->finance(self::READS_ALL);
        $incident = $this->lostBy($me);
        $this->propose($incident, '400.75');
        $this->decide($gm, 'reject', ['note' => 'كثير']);
        $this->propose($incident, '317.25');
        $this->decide($gm, 'approve');
        [$refused, $approved] = $incident->deductions()->get()->all();
        Sanctum::actingAs($me);

        foreach (['/api/me/custody', "/api/hr/employees/{$me->employee_id}/custody", "/api/custody/items/{$incident->handover->item_id}"] as $url) {
            $body = (string) $this->getJson($url)->assertOk()->getContent();
            $this->assertStringContainsString('317.25', $body, $url);
            $this->assertStringNotContainsString('400.75', $body, $url);
        }
        $this->getJson("/api/custody/deductions/{$approved->id}")->assertOk()->assertJsonPath('data.can', ['decide' => false, 'cancel' => false, 'take' => false]);
        $this->getJson("/api/custody/deductions/{$refused->id}")->assertNotFound();

        $listed = $this->getJson('/api/auth/audit-logs?per_page=100')->assertOk()->json('data.*.id');
        $this->assertNotSame([], array_intersect($this->rows('custody_deduction', [$approved->id]), $listed));
        foreach ([...$this->rows('custody_deduction', [$refused->id]), ...$this->rows('custody_incident', [$incident->id])] as $row) {
            $this->assertNotContains($row, $listed);
            $this->getJson("/api/auth/audit-logs/{$row}")->assertNotFound();
        }
        $this->assertSame([], $this->getJson('/api/custody?tab=deductions')->json('data'), 'their own is not theirs to settle');
    }

    public function test_others_still_read_it(): void
    {
        $gm = $this->gm();
        $incident = $this->lostBy($this->finance());
        $id = $this->propose($incident, '317.25');
        $reader = $this->finance(self::READS_ALL);
        $rows = [...$this->rows('custody_deduction', [$id]), ...$this->rows('custody_incident', [$incident->id]), ...$this->rows('approval', Approval::query()->pluck('id')->all())];

        $listed = $this->getJson('/api/auth/audit-logs?per_page=100')->assertOk()->json('data.*.id');
        $this->assertSame([], array_diff($rows, $listed));
        $seen = $this->getJson("/api/auth/audit-logs/{$this->rows('custody_deduction', [$id])[0]}")->assertOk();
        $this->assertSame('317.25', (string) $seen->json('data.new_values.amount'));

        // Why it was refused is on its step, which `approvals.view` alone does not open.
        $this->decide($gm, 'reject', ['note' => 'كثير جداً']);
        $step = collect($this->rows('approval_step', Approval::sole()->steps->modelKeys()))->last();
        $this->actingAsUserWithPermissions(['approvals.view', 'auth.audit.view', 'auth.audit.viewValues']);
        $this->assertStringNotContainsString('كثير جداً', (string) json_encode($this->getJson("/api/auth/audit-logs/{$step}")->assertOk()->json(), JSON_UNESCAPED_UNICODE));
        Sanctum::actingAs($reader);
        $this->assertStringContainsString('كثير جداً', (string) json_encode($this->getJson("/api/auth/audit-logs/{$step}")->assertOk()->json(), JSON_UNESCAPED_UNICODE));
    }

    /** Why one that was approved was cancelled is Finance's own. */
    public function test_why_it_was_cancelled(): void
    {
        $gm = $this->gm();
        $me = $this->finance(self::READS_ALL);
        $id = $this->propose($this->lostBy($me), '317.25');
        $this->decide($gm, 'approve');
        $this->finance();
        $this->postJson("/api/custody/deductions/{$id}/cancel", ['reason' => 'وعد خفي'])->assertOk();

        Sanctum::actingAs($me);
        foreach ($this->rows('custody_deduction', [$id]) as $row) {
            $this->getJson("/api/auth/audit-logs/{$row}")->assertNotFound();
        }
    }

    /** Nobody finds out by trying one number after another. */
    public function test_ones_own_answers_as_one_that_does_not_exist(): void
    {
        $this->gm();
        $me = $this->finance();
        $mine = $this->propose($this->lostBy($me), '10');
        $another = $this->propose($this->incident($this->signed($this->leaver())), '10');

        Sanctum::actingAs($me);
        foreach ([$mine, 999] as $id) {
            $this->getJson("/api/custody/deductions/{$id}")->assertNotFound();
            $this->postJson("/api/custody/deductions/{$id}/cancel")->assertNotFound();
            $this->postJson("/api/custody/deductions/{$id}/taken")->assertNotFound();
        }

        $employee = $this->leaver();
        $theirs = $this->propose($this->incident($this->signed($employee)), '10');
        Sanctum::actingAs($employee->user);
        $answers = array_map(fn (int $id) => $this->getJson("/api/custody/deductions/{$id}")->assertNotFound()->json(), [$another, $theirs, 999]);
        $this->assertSame($answers[2], $answers[0]);
        $this->assertSame($answers[2], $answers[1]);
    }

    /** The requests themselves are on the trail, with the number of what they were about. */
    public function test_the_requests_do_not_tell_them(): void
    {
        $gm = $this->gm();
        $me = $this->finance(self::READS_ALL);
        $incident = $this->lostBy($me);
        $this->finance();
        $this->postJson("/api/custody/incidents/{$incident->id}/waive", ['reason' => 'عفو'])->assertOk();
        $mine = $this->propose($incident, '10');
        $this->getJson("/api/custody/deductions/{$mine}")->assertOk();
        $approval = Approval::sole();
        $this->decide($gm, 'reject', ['note' => 'لا']);
        $about = ["incidents/{$incident->id}/waive", "incidents/{$incident->id}/deductions", "deductions/{$mine} ", "approvals/{$approval->id}/steps"];

        // One whose number begins with the same digits is another's.
        $another = $this->deduction($this->incident($this->signed($this->leaver())), DeductionStatus::Approved);
        DB::table('custody_deductions')->where('id', $another->id)->update(['id' => "{$mine}0"]);
        $this->finance();
        $this->getJson("/api/custody/deductions/{$mine}0")->assertOk();

        Sanctum::actingAs($me);
        $said = implode("\n", $this->getJson('/api/auth/audit-logs?per_page=100&event=api_request')->assertOk()->json('data.*.description'));
        foreach ($about as $path) {
            $this->assertStringNotContainsString($path, $said);
        }
        $this->assertStringContainsString("deductions/{$mine}0 ", $said);

        $this->finance(self::READS_ALL);
        $said = implode("\n", $this->getJson('/api/auth/audit-logs?per_page=100&event=api_request')->assertOk()->json('data.*.description'));
        foreach ($about as $path) {
            $this->assertStringContainsString($path, $said);
        }
    }

    private function assertTellsNothing(User $me): void
    {
        $this->gm();
        $incident = $this->lostBy($me);
        $this->finance();
        $this->postJson("/api/custody/incidents/{$incident->id}/waive", ['reason' => 'عفو خفي'])->assertOk();
        $id = $this->propose($incident, '317.25');
        $approval = Approval::sole();
        Sanctum::actingAs($me);

        foreach (['/api/me/custody', '/api/custody', '/api/custody?tab=lost', '/api/custody?tab=deductions', "/api/custody/items/{$incident->handover->item_id}",
            "/api/hr/employees/{$me->employee_id}/custody", '/api/approvals', '/api/auth/audit-logs?per_page=100', '/api/auth/notifications'] as $url) {
            $body = (string) json_encode($this->getJson($url)->assertOk()->json(), JSON_UNESCAPED_UNICODE);
            foreach (['317.25', 'عفو خفي', 'undecided', '"waiting"'] as $secret) {
                $url === '/api/me/custody' && $secret === '"waiting"' || $this->assertStringNotContainsString($secret, $body, $url);
            }
        }
        $this->assertSame(0, $this->getJson('/api/custody')->json('counts.deductions'));
        $this->getJson("/api/custody/deductions/{$id}")->assertNotFound();
        $this->getJson("/api/approvals/{$approval->id}")->assertNotFound();
        $this->postJson("/api/approvals/{$approval->id}/steps/{$approval->steps->sole()->id}/approve")->assertNotFound();

        $rows = [
            ...$this->rows('custody_deduction', [$id]),
            ...$this->rows('custody_incident', [$incident->id]),
            ...$this->rows('approval', [$approval->id]),
            ...$this->rows('approval_step', $approval->steps->modelKeys()),
        ];
        $this->assertGreaterThanOrEqual(4, count($rows));
        foreach ($rows as $row) {
            $this->getJson("/api/auth/audit-logs/{$row}")->assertNotFound();
        }
    }

    private function lostBy(User $me): CustodyIncident
    {
        return $this->incident($this->signed($me->employee, ['status' => HandoverStatus::Lost]), ['kind' => IncidentKind::Lost, 'value' => '450']);
    }

    /** By a colleague in Finance. */
    private function propose(CustodyIncident $incident, string $amount): int
    {
        $this->finance();

        return $this->postJson("/api/custody/incidents/{$incident->id}/deductions", ['amount' => $amount])->assertCreated()->json('data.id');
    }

    private function decide(User $gm, string $how, array $with = []): void
    {
        $approval = CustodyDeduction::query()->latest('id')->first()->approval;
        Sanctum::actingAs($gm);
        $this->postJson("/api/approvals/{$approval->id}/steps/{$approval->steps->sole()->id}/{$how}", $with)->assertOk();
    }

    /** @return list<int> the audit rows about these */
    private function rows(string $type, array $ids): array
    {
        return DB::table('audit_logs')->where('auditable_type', $type)->whereIn('auditable_id', $ids)->orderBy('id')->pluck('id')->all();
    }
}
