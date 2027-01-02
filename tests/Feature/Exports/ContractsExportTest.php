<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\HR\Enums\EmployeeDocumentType;
use App\Modules\HR\Enums\RenewalAdvice;
use App\Modules\HR\Models\Employee;
use App\Modules\HR\Models\JobTitle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\HR\Contracts\ContractFixtures;
use Tests\TestCase;

/** GET /api/hr/contracts/export (HR's home and the Excel files, its design §6.4). */
class ContractsExportTest extends TestCase
{
    use ContractFixtures;
    use ReadsExports;
    use RefreshDatabase;

    private const URL = '/api/hr/contracts/export';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-06-15 10:00:00');
    }

    private function ending(string $to, array $with = [], array $contract = []): Employee
    {
        $employee = $this->contracted($with);
        $this->contractOf($employee, '2026-01-01', $to, $contract);

        return $employee;
    }

    public function test_it_holds_the_whole_list_in_its_order(): void
    {
        foreach (range(1, 18) as $n) {
            $this->ending('2026-06-'.(40 - $n > 30 ? 30 - $n : 40 - $n));
        }
        $this->contracted();
        $this->contractsUser();

        $file = $this->export(self::URL.'?per_page=5&page=2');

        $list = array_column(array_column($this->getJson('/api/hr/contracts?per_page=50')->json('data'), 'employee'), 'employee_number');
        $this->assertCount(19, $list);
        $this->assertSame($list, array_column($file['rows'], 'الرقم الوظيفي'));
        $this->assertSame('العقود-2026-06-15.xlsx', $file['name']);
        $this->assertSame(['الملخص', 'العقود'], $file['sheets']);
    }

    public function test_what_a_row_says(): void
    {
        $unit = $this->unit('المشاريع');
        $title = JobTitle::create(['name' => 'محاسب']);
        $employee = $this->ending('2026-06-25', ['department_id' => $unit->id, 'job_title_id' => $title->id], [
            'hr_note' => 'ملاحظتنا', 'advice' => RenewalAdvice::DoNotRenew, 'advice_note' => 'تأخر كثيراً', 'advised_at' => now(),
        ]);
        $employee->contracts()->first()->update(['employee_document_id' => $this->paper($employee, EmployeeDocumentType::Contract)->id]);
        $bare = $this->contracted();
        $this->contractsUser();

        $rows = array_column($this->export(self::URL)['rows'], null, 'الرقم الوظيفي');

        $this->assertSame([
            'الرقم الوظيفي' => $employee->employee_number, 'الاسم' => $employee->full_name, 'الإدارة' => 'المشاريع', 'القسم' => '', 'المكتب' => '',
            'المسمى الوظيفي' => 'محاسب', 'نوع التوظيف' => 'متعاقد', 'حالة العقد' => 'ينتهي قريباً', 'نوع العقد' => $employee->contracts()->first()->kind->label(),
            'من' => 'date:2026-01-01', 'إلى' => 'date:2026-06-25', 'ينتهي فعلياً' => 'date:2026-06-25', 'الأيام الباقية' => 10, 'نسخة موقعة' => 'نعم',
            'رأي المدير' => RenewalAdvice::DoNotRenew->label(), 'ملاحظة المدير' => 'تأخر كثيراً', 'ملاحظة الموارد البشرية' => 'ملاحظتنا',
        ], $rows[$employee->employee_number]);
        $this->assertSame(['بلا عقد', '', '', '', ''], [
            $rows[$bare->employee_number]['حالة العقد'], $rows[$bare->employee_number]['من'], $rows[$bare->employee_number]['الأيام الباقية'],
            $rows[$bare->employee_number]['نسخة موقعة'], $rows[$bare->employee_number]['رأي المدير'],
        ]);
    }

    public function test_my_own_note_and_opinion_are_empty(): void
    {
        $me = $this->ending('2026-06-25', [], ['hr_note' => 'سر الموارد', 'advice' => RenewalAdvice::DoNotRenew, 'advice_note' => 'سر المدير', 'advised_at' => now()]);
        $this->contractsUser(employee: $me);

        $file = $this->export(self::URL);

        $this->assertSame($me->employee_number, $file['rows'][0]['الرقم الوظيفي']);
        $this->assertSame(['', '', ''], [$file['rows'][0]['رأي المدير'], $file['rows'][0]['ملاحظة المدير'], $file['rows'][0]['ملاحظة الموارد البشرية']]);
        foreach (['سر الموارد', 'سر المدير', RenewalAdvice::DoNotRenew->label()] as $secret) {
            $this->assertStringNotContainsString($secret, $file['text']);
        }
    }

    public function test_a_tab_and_its_filters(): void
    {
        $unit = $this->unit('المشاريع');
        $soon = $this->ending('2026-06-25', ['department_id' => $unit->id]);
        $this->ending('2026-06-01', ['department_id' => $unit->id]);
        $this->ending('2026-06-26');
        $this->contractsUser();

        $file = $this->export(self::URL."?state=ending&department_id={$unit->id}&without_copy=1&kind=".$soon->contracts()->first()->kind->value);

        $this->assertSame([$soon->employee_number], array_column($file['rows'], 'الرقم الوظيفي'));
        $this->assertSame('العقود-ينتهي-قريباً-2026-06-15.xlsx', $file['name']);
        $summary = $this->summaryOf($file);
        foreach ([['العقود، ينتهي قريباً'], ['نوع العقد', $soon->contracts()->first()->kind->label()], ['النسخة الموقعة', 'بلا نسخة موقعة'], ['الوحدة', 'المشاريع وما تحتها'], ['ينتهي قريباً', 1]] as $line) {
            $this->assertContains($line, $summary);
        }
        $this->assertNotContains(['عقده منتهٍ', 1], $summary);

        $all = $this->summaryOf($this->export(self::URL));
        foreach ([['العقود'], ['التصفية', 'بلا تصفية'], ['العدد', 3], ['ينتهي قريباً', 2], ['عقده منتهٍ', 1]] as $line) {
            $this->assertContains($line, $all);
        }
    }

    public function test_a_scoped_reader_and_one_without_it(): void
    {
        $unit = $this->unit('المشاريع');
        $near = $this->ending('2026-06-25', ['department_id' => $unit->id]);
        $this->ending('2026-06-25', ['department_id' => $this->unit('المالية')->id]);
        $this->contractsUser([], ScopeType::Unit, $unit->id);

        $file = $this->export(self::URL);

        $this->assertSame([$near->employee_number], array_column($file['rows'], 'الرقم الوظيفي'));
        $this->assertStringContainsString('ضمن الوحدات المسموحة لمُصدِّر الملف.', $file['text']);
        $this->assertSame('contracts', json_decode((string) DB::table('audit_logs')->where('event', 'hr_report_exported')->sole()->new_values, true)['report']);

        $this->actingAsScopedUser(['hr.employees.view'], ScopeType::Company);
        $this->getJson(self::URL)->assertForbidden();
    }
}
