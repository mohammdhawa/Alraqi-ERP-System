<?php

declare(strict_types=1);

namespace Tests\Feature\Requests;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Leave\Models\LeaveRequest;
use App\Shared\Services\AttachmentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Who meets these outside their own page: the general list and the audit log (plan R3, R8). */
class RequestApprovalVisibilityTest extends TestCase
{
    use RefreshDatabase;
    use RequestFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(AttachmentStore::DISK);
        $this->company();
    }

    public function test_the_general_list_does_not_show_them(): void
    {
        $id = $this->sent()->approval->id;
        $sees = fn (): array => [
            in_array($id, array_column($this->getJson('/api/approvals')->assertOk()->json('data'), 'id'), true),
            $this->getJson("/api/approvals/{$id}")->status(),
        ];

        $this->actingAsUserWithPermissions(['approvals.view']);
        $this->assertSame([false, 403], $sees());
        $this->reader(extra: ['approvals.view']);
        $this->assertSame([true, 200], $sees());
        $this->reader(ScopeType::Unit, $this->unit->id, ['approvals.view']);
        $this->assertSame([false, 403], $sees());

        foreach ([$this->staff, $this->manager, $this->hrManager] as $party) {
            $this->as($party);
            $this->getJson("/api/approvals/{$id}")->assertOk();
        }
    }

    public function test_the_audit_log_keeps_them(): void
    {
        $request = $this->sent(body: ['text' => 'نص', 'attachments' => [UploadedFile::fake()->create('تقرير طبي.pdf', 10, 'application/pdf')]]);
        $approval = $request->approval;
        $this->actingAsAdmin();
        $this->patchJson("/api/approvals/{$approval->id}/steps/{$approval->steps[0]->id}/assignee", ['employee_id' => $this->employee($this->unit)->id, 'reason' => 'في إجازة طويلة'])->assertOk();

        $rows = [];
        foreach ([
            'administrative_request' => [$request->id],
            'approval'               => [$approval->id],
            'approval_step'          => $approval->steps->modelKeys(),
            'approval_reassignment'  => $approval->reassignments()->pluck('id')->all(),
            'attachment'             => $request->attachments->modelKeys(),
        ] as $type => $ids) {
            $found = DB::table('audit_logs')->where('auditable_type', $type)->whereIn('auditable_id', $ids)->pluck('id')->all();
            $this->assertNotSame([], $found, $type);
            $rows = [...$rows, ...$found];
        }
        $leave = LeaveRequest::factory()->create();
        $leaveRow = DB::table('audit_logs')->where('auditable_type', 'leave_request')->where('auditable_id', $leave->id)->value('id');

        $all = ['auth.audit.view', 'auth.audit.viewValues', 'approvals.view', 'leave.requests.view'];
        $this->actingAsUserWithPermissions($all);
        foreach ($rows as $row) {
            $this->getJson("/api/auth/audit-logs/{$row}")->assertOk()->assertJsonMissingPath('data.new_values');
        }
        $this->getJson("/api/auth/audit-logs/{$leaveRow}")->assertOk()->assertJsonStructure(['data' => ['new_values']]);

        $this->actingAsUserWithPermissions([...$all, 'hr.requests.view']);
        foreach ($rows as $row) {
            $this->getJson("/api/auth/audit-logs/{$row}")->assertOk()->assertJsonStructure(['data' => ['new_values']]);
        }
    }
}
