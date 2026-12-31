<?php

declare(strict_types=1);

namespace Tests\Feature\Requests;

use App\Modules\Requests\Models\AdministrativeRequestType;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RequestTablesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_types_there_are_from_the_start(): void
    {
        $this->assertSame([
            ['data_change', 'تعديل بيانات', ['hr'], 2, true, true],
            ['general', 'طلب عام', ['manager', 'hr'], 2, true, true],
        ], AdministrativeRequestType::query()->orderBy('id')->get()->map(static fn (AdministrativeRequestType $type): array => [
            $type->key->value, $type->name, $type->route, $type->attachment->value, $type->is_active, $type->isBuiltIn(),
        ])->all());
    }

    public function test_a_built_in_type_is_there_once(): void
    {
        $this->expectException(UniqueConstraintViolationException::class);

        DB::table('administrative_request_types')->insert(['key' => 'general', 'name' => 'آخر', 'route' => '["hr"]', 'attachment' => 1]);
    }
}
