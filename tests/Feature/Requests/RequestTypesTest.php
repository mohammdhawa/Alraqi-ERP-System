<?php

declare(strict_types=1);

namespace Tests\Feature\Requests;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Requests\Enums\AttachmentRule;
use App\Modules\Requests\Enums\RequestKind;
use App\Modules\Requests\Models\AdministrativeRequestType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The types HR manages (administrative requests design §8). */
class RequestTypesTest extends TestCase
{
    use RefreshDatabase;
    use RequestFixtures;

    private const URL = '/api/requests/types';

    protected function setUp(): void
    {
        parent::setUp();
        $this->company();
    }

    private function hr(): void
    {
        $this->actingAsUserWithPermissions(['hr.requests.types.manage']);
    }

    private function add(array $with = []): TestResponse
    {
        $this->hr();

        return $this->postJson(self::URL, ['name' => 'طلب بطاقة دخول', 'route' => ['manager', 'hr'], 'attachment' => 1, ...$with]);
    }

    /** @return array<string, mixed> */
    private function listed(int $id): array
    {
        $this->hr();

        return collect($this->getJson(self::URL)->assertOk()->json('data'))->firstWhere('id', $id);
    }

    public function test_adding_one(): void
    {
        $added = $this->add(['description' => 'للزوار والموظفين', 'route' => [['unit' => (string) $this->unit->id], 'hr'], 'attachment' => 2])->assertCreated()->json('data');
        $this->assertSame([
            'id'          => $added['id'], 'key' => null, 'name' => 'طلب بطاقة دخول', 'description' => 'للزوار والموظفين',
            'route'       => [
                ['kind' => 'unit', 'unit' => ['id' => $this->unit->id, 'name' => 'المشاريع'], 'label' => 'مدير المشاريع'],
                ['kind' => 'hr', 'unit' => null, 'label' => 'مدير الموارد البشرية'],
            ],
            'attachment'  => ['value' => 2, 'label' => 'اختياري'], 'is_active' => true, 'built_in' => false, 'used' => false, 'problem' => null,
        ], $added);
        $this->assertSame([['unit' => $this->unit->id], 'hr'], AdministrativeRequestType::findOrFail($added['id'])->route);

        $request = $this->sent($this->staff, AdministrativeRequestType::findOrFail($added['id']));
        $this->assertSame([$this->manager->id, $this->hrManager->id], $request->approval->steps->map(static fn ($step): int => (int) $step->approver_id)->all());

        $this->hr();
        $list = $this->getJson(self::URL)->assertOk()->json('data');
        $this->assertSame([['data_change', true], ['general', true], [null, false]], array_map(static fn (array $one): array => [$one['key'], $one['built_in']], $list));
        $this->assertSame([false, false, true], array_column($list, 'used'));
        $this->assertSame([['kind' => 'manager', 'unit' => null, 'label' => 'المدير المباشر'], ['kind' => 'hr', 'unit' => null, 'label' => 'مدير الموارد البشرية']], $list[1]['route']);
    }

    public function test_what_a_type_needs(): void
    {
        $this->addedType(['name' => 'موجود']);
        $this->addedType(['name' => 'محذوف'])->delete();
        ($gone = $this->hrUnit->replicate(['code'])->fill(['name' => 'منحلّة', 'code' => null, 'manager_id' => null]))->save();
        $gone->delete();

        foreach ([null, '', str_repeat('س', 101), 'موجود', 'طلب عام'] as $name) {
            $this->add(['name' => $name])->assertUnprocessable()->assertJsonValidationErrors('name');
        }
        foreach ([null, [], 'hr', ['hr', 'manager', ['unit' => $this->unit->id], ['unit' => $this->hrUnit->id]], ['boss'], [['unit' => $gone->id]], [['unit' => 'x']], [['unit' => $this->unit->id, 'more' => 1]],
            ['hr', 'hr'], [['unit' => $this->unit->id], ['unit' => (string) $this->unit->id]]] as $route) {
            $this->add(['route' => $route])->assertUnprocessable()->assertJsonValidationErrors('route');
        }
        $this->add(['attachment' => 4])->assertUnprocessable()->assertJsonValidationErrors('attachment');
        $this->add(['description' => str_repeat('س', 501)])->assertUnprocessable()->assertJsonValidationErrors('description');
        $this->assertSame(3, AdministrativeRequestType::count());

        $id = $this->add(['name' => 'محذوف'])->assertCreated()->json('data.id');
        $this->patchJson(self::URL."/{$id}", ['name' => 'محذوف', 'description' => null])->assertOk();
        $this->patchJson(self::URL."/{$id}", ['name' => 'موجود'])->assertUnprocessable();
    }

    public function test_a_built_in_type(): void
    {
        $type = $this->typeOf(RequestKind::General);
        $this->hr();

        foreach (['name' => 'آخر', 'route' => ['hr'], 'attachment' => 1] as $field => $value) {
            $this->patchJson(self::URL."/{$type->id}", ['is_active' => false, $field => $value])->assertUnprocessable()
                ->assertJsonValidationErrors([$field => 'لا يتغيّر في الأنواع الأساسية إلا الشرح والتفعيل.']);
        }
        $this->assertTrue($type->refresh()->is_active);
        $this->deleteJson(self::URL."/{$type->id}")->assertUnprocessable()->assertJsonPath('message', 'لا يُحذف نوع أساسي.');

        $this->patchJson(self::URL."/{$type->id}", ['is_active' => false, 'description' => 'اكتب ما تريد'])->assertOk()->assertJsonPath('data.description', 'اكتب ما تريد');
        $this->send($this->staff, $type, ['text' => 'نص'])->assertUnprocessable();
    }

    public function test_what_was_sent_is_not_changed(): void
    {
        $type = $this->addedType(['name' => 'الاسم الأول', 'route' => ['manager']]);
        $request = $this->sent($this->staff, $type);

        $this->hr();
        $this->patchJson(self::URL."/{$type->id}", ['name' => 'الاسم الثاني', 'route' => ['hr'], 'attachment' => 3])->assertOk();
        $this->send($this->staff, $type, ['text' => 'نص'])->assertUnprocessable()->assertJsonValidationErrors('attachments');
        $this->hr();
        $this->patchJson(self::URL."/{$type->id}", ['is_active' => false])->assertOk();

        $this->as($this->staff);
        $this->assertSame('الاسم الأول', $this->getJson("/api/requests/{$request->id}")->assertOk()->json('data.type.name'));
        $this->decide($request, $this->manager, true)->assertOk();
        $this->assertSame('معتمد', $request->refresh()->status->label());
        $this->send($this->staff, $type, ['text' => 'نص'])->assertUnprocessable()->assertJsonValidationErrors('type_id');
    }

    public function test_deleting(): void
    {
        $unused = $this->addedType();
        $used = $this->addedType();
        $request = $this->sent($this->staff, $used);

        $this->hr();
        $this->deleteJson(self::URL."/{$unused->id}")->assertOk()->assertJsonPath('message', 'حُذف نوع الطلب.');
        $this->assertSoftDeleted($unused);
        $this->deleteJson(self::URL."/{$used->id}")->assertOk()->assertJsonPath('message', 'نوع الطلب مستخدم، فأُوقف بدلاً من حذفه.')->assertJsonPath('data.is_active', false);
        $this->assertNotSoftDeleted($used);
        $this->as($this->staff);
        $this->getJson("/api/requests/{$request->id}")->assertOk();
    }

    public function test_a_unit_that_is_gone(): void
    {
        ($unit = $this->hrUnit->replicate(['code'])->fill(['name' => 'المستودع', 'code' => null, 'manager_id' => null]))->save();
        $unit->update(['manager_id' => $this->employee($unit)->id]);
        $type = $this->addedType(['route' => ['manager', ['unit' => $unit->id]]]);
        $this->assertNull($this->listed($type->id)['problem']);

        $unit->update(['manager_id' => null]);
        $this->assertSame('لا مدير لوحدة «المستودع».', $this->listed($type->id)['problem']);
        $this->send($this->staff, $type, ['text' => 'نص'])->assertUnprocessable()->assertJsonPath('message', 'لا يمكن تقديم الطلب: منصب مدير «المستودع» شاغر.');

        $unit->delete();
        $listed = $this->listed($type->id);
        $this->assertSame(['الوحدة لم تعد موجودة.', 'مدير المستودع'], [$listed['problem'], $listed['route'][1]['label']]);
        $this->send($this->staff, $type, ['text' => 'نص'])->assertUnprocessable()->assertJsonPath('message', 'لا يمكن تقديم الطلب: الوحدة المحددة لم تعد موجودة.');
    }

    public function test_hr_with_no_manager(): void
    {
        $added = $this->addedType(['route' => ['hr']]);
        $this->assertNull($this->listed($added->id)['problem']);

        $this->hrUnit->update(['manager_id' => null]);
        foreach ([$added->id, $this->typeOf(RequestKind::DataChange)->id, $this->typeOf(RequestKind::General)->id] as $id) {
            $this->assertSame('لا مدير لوحدة «الموارد البشرية».', $this->listed($id)['problem']);
        }
        $this->assertNull($this->listed($this->addedType(['route' => ['manager']])->id)['problem']);
    }

    public function test_who_may(): void
    {
        $id = $this->addedType()->id;
        $refused = function () use ($id): void {
            $this->getJson(self::URL)->assertForbidden();
            $this->postJson(self::URL, ['name' => 'جديد', 'route' => ['hr'], 'attachment' => AttachmentRule::None->value])->assertForbidden();
            $this->patchJson(self::URL."/{$id}", ['name' => 'جديد'])->assertForbidden();
            $this->deleteJson(self::URL."/{$id}")->assertForbidden();
        };

        $this->reader();
        $refused();
        $this->actingAsScopedUser(['hr.requests.types.manage'], ScopeType::Unit, $this->unit->id);
        $refused();
    }
}
