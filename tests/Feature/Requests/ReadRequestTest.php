<?php

declare(strict_types=1);

namespace Tests\Feature\Requests;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\Governorate;
use App\Modules\HR\Enums\MaritalStatus;
use App\Modules\Requests\Enums\RequestKind;
use App\Modules\Requests\Models\AdministrativeRequest;
use App\Shared\Services\AttachmentStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReadRequestTest extends TestCase
{
    use RefreshDatabase;
    use RequestFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(AttachmentStore::DISK);
        $this->company();
    }

    /** @return array<string, mixed> */
    private function read(AdministrativeRequest $request): array
    {
        return $this->getJson("/api/requests/{$request->id}")->assertOk()->json('data');
    }

    public function test_who_reads_it_follows_the_unit(): void
    {
        $request = $this->sent();
        $url = "/api/requests/{$request->id}";
        $reads = function () use ($url): void {
            foreach ([$this->staff, $this->manager, $this->hrManager] as $party) {
                $this->as($party);
                $this->getJson($url)->assertOk();
            }
        };

        $reads();
        $this->decide($request, $this->manager, true)->assertOk();
        $reads();
        $this->decide($request, $this->hrManager, true)->assertOk();
        $reads();

        foreach ([$this->gm, $this->employee($this->unit)] as $other) {
            $this->as($other);
            $this->getJson($url)->assertForbidden();
        }
        $this->actingAsUserWithPermissions(['approvals.view']);
        $this->getJson($url)->assertForbidden();

        $over = function (int $unit) use ($url): int {
            $this->reader(ScopeType::Unit, $unit);

            return $this->getJson($url)->status();
        };
        $this->assertSame([200, 403], [$over($this->unit->id), $over($this->hrUnit->id)]);
        $this->staff->update(['department_id' => $this->hrUnit->id]);
        $this->assertSame([403, 200], [$over($this->unit->id), $over($this->hrUnit->id)]);
    }

    public function test_who_may_decide(): void
    {
        $request = $this->sent();
        $can = function ($who) use ($request): array {
            $this->as($who);

            return $this->read($request)['can'];
        };

        $this->assertSame(['decide' => false, 'withdraw' => true], $can($this->staff));
        $this->assertSame(['decide' => true, 'withdraw' => false], $can($this->manager));
        $this->assertSame(['decide' => false, 'withdraw' => false], $can($this->hrManager));
        $this->reader();
        $this->assertSame(['decide' => false, 'withdraw' => false], $this->read($request)['can']);

        $this->decide($request, $this->manager, true)->assertOk();
        $this->assertSame(['decide' => false, 'withdraw' => false], $can($this->staff));
        $this->assertSame(['decide' => true, 'withdraw' => false], $can($this->hrManager));
    }

    public function test_before_and_after(): void
    {
        [$here, $there, $elsewhere] = Governorate::cases();
        $this->staff->update(['phone' => '0933000111', 'residence_governorate' => $here, 'marital_status' => MaritalStatus::Single, 'wives_count' => 0]);
        $request = $this->sent(null, $this->typeOf(RequestKind::DataChange), ['changes' => ['phone' => '0944000111', 'residence_governorate' => $there->value]]);
        $this->staff->update(['residence_governorate' => $elsewhere]);

        $shown = static fn (?Governorate $one): ?array => $one === null ? null : ['value' => $one->value, 'label' => $one->label()];
        $text = static fn (string $one): array => ['value' => $one, 'label' => $one];
        $this->as($this->hrManager);
        $this->assertSame([
            ['field' => 'phone', 'label' => 'الهاتف', 'from' => $text('0933000111'), 'to' => $text('0944000111'), 'now' => $text('0933000111'), 'moved' => false],
            ['field' => 'residence_governorate', 'label' => 'محافظة الإقامة', 'from' => $shown($here), 'to' => $shown($there), 'now' => $shown($elsewhere), 'moved' => true],
        ], $this->read($request)['changes']);

        $this->decide($request, $this->hrManager, true)->assertOk();
        foreach ($this->read($request)['changes'] as $change) {
            $this->assertSame([null, null], [$change['now'], $change['moved']]);
        }
    }

    public function test_a_file(): void
    {
        $file = ['attachments' => [UploadedFile::fake()->create('تقرير.pdf', 10, 'application/pdf')]];
        $request = $this->sent(body: ['text' => 'نص', ...$file]);
        $other = $this->sent(body: ['text' => 'نص', ...$file]);
        $url = "/api/requests/{$request->id}/attachments/{$request->attachments->sole()->id}";

        $this->as($this->manager);
        $this->get($url)->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->getJson("/api/requests/{$request->id}/attachments/{$other->attachments->sole()->id}")->assertNotFound();
        $this->as($this->gm);
        $this->getJson($url)->assertForbidden();
    }

    public function test_mine_are_mine(): void
    {
        $first = $this->sent();
        $this->decide($first, $this->manager, false, 'لا')->assertOk();
        $second = $this->sent();
        $this->sent($this->manager);

        $this->as($this->staff);
        $mine = $this->getJson('/api/me/requests')->assertOk()->json('data');
        $this->assertSame([$second->id, $first->id], array_column($mine, 'id'));
        $this->assertSame([true, false], array_column(array_column($mine, 'can'), 'withdraw'));
        $this->assertSame([$first->id], array_column($this->getJson('/api/me/requests?state=rejected')->json('data'), 'id'));
        $this->assertSame(1, $this->getJson('/api/me/requests?per_page=1')->json('meta.per_page'));
        $this->getJson('/api/me/requests?state=else')->assertUnprocessable();

        $this->actingAsRolelessUser();
        $this->getJson('/api/me/requests')->assertForbidden();
    }

    public function test_the_contract_of_the_resources(): void
    {
        $request = $this->sent(body: ['text' => 'نص', 'attachments' => [UploadedFile::fake()->create('تقرير.pdf', 10, 'application/pdf')]]);
        $this->reader();

        $row = $this->getJson('/api/requests')->assertOk()->json('data.0');
        $this->assertSame(['id', 'type', 'state', 'employee', 'summary', 'waiting_with', 'sent_at', 'decided_at'], array_keys($row));
        $full = $this->read($request);
        $this->assertSame(['id', 'type', 'state', 'employee', 'text', 'changes', 'attachments', 'approval', 'sent_at', 'decided_at', 'can'], array_keys($full));
        $this->assertSame(['id' => $request->type_id, 'key' => 'general', 'name' => 'طلب عام'], $full['type']);
        $this->assertSame(['value' => 1, 'label' => 'قيد الاعتماد'], $full['state']);
        $this->assertNull($full['changes']);
        $this->assertSame('تقرير.pdf', $full['attachments'][0]['name']);
        $this->assertSame($request->approval->id, $full['approval']['id']);
    }
}
