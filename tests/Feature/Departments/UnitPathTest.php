<?php

declare(strict_types=1);

namespace Tests\Feature\Departments;

use App\Modules\Departments\Enums\DepartmentLevel;
use App\Modules\Departments\Models\Department;
use App\Modules\Departments\Support\UnitPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UnitPathTest extends TestCase
{
    use RefreshDatabase;

    private function unit(string $name, DepartmentLevel $level, ?Department $parent = null): Department
    {
        return Department::create(['name' => $name, 'level' => $level, 'parent_id' => $parent?->id]);
    }

    public function test_each_level_in_its_place(): void
    {
        $top = $this->unit('الإدارة العامة', DepartmentLevel::GeneralAdministration);
        $division = $this->unit('إدارة أ', DepartmentLevel::Division, $top);
        $section = $this->unit('قسم أ', DepartmentLevel::Section, $division);
        $office = $this->unit('مكتب أ', DepartmentLevel::Office, $section);
        $direct = $this->unit('مكتب الإدارة', DepartmentLevel::Office, $division);
        $gone = $this->unit('قسم محلول', DepartmentLevel::Section, $division);
        $gone->delete();

        DB::enableQueryLog();
        $units = UnitPath::load();
        $path = static fn (?string $division, ?string $section = null, ?string $office = null): array => compact('division', 'section', 'office');

        $this->assertSame($path('الإدارة العامة'), $units->of($top->id));
        $this->assertSame($path('إدارة أ'), $units->of($division->id));
        $this->assertSame($path('إدارة أ', 'قسم أ'), $units->of($section->id));
        $this->assertSame($path('إدارة أ', 'قسم أ', 'مكتب أ'), $units->of($office->id));
        $this->assertSame($path('إدارة أ', null, 'مكتب الإدارة'), $units->of($direct->id));
        $this->assertSame($path('إدارة أ', 'قسم محلول'), $units->of($gone->id));
        $this->assertSame($path(null), $units->of(null));
        $this->assertSame($path(null), $units->of(999));

        $this->assertSame($division->id, $units->divisionOf($office->id)?->id);
        $this->assertSame($top->id, $units->divisionOf($top->id)?->id);
        $this->assertNull($units->divisionOf(null));
        $this->assertCount(1, DB::getQueryLog());
    }
}
