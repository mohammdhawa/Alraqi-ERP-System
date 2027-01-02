<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Modules\Auth\Enums\ScopeType;
use App\Modules\Custody\Enums\DeductionStatus;
use App\Modules\Custody\Enums\HandoverStatus;
use App\Modules\Custody\Enums\IncidentKind;
use App\Modules\Custody\Enums\ItemState;
use App\Modules\Custody\Enums\ItemType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Custody\CustodyFixtures;
use Tests\TestCase;

/** GET /api/custody/export (custody design §12). */
class CustodyExportTest extends TestCase
{
    use CustodyFixtures;
    use ReadsExports;
    use RefreshDatabase;

    private const URL = '/api/custody/export';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-20 10:00:00');
    }

    public function test_what_a_row_says(): void
    {
        $unit = $this->unit('المشاريع');
        $person = $this->leaver(['department_id' => $unit->id]);
        $this->handed($person, ['handed_on' => null], $this->item(['type' => ItemType::Car, 'name' => '=Kia']));
        $this->signed($person, ['handed_on' => '2027-01-12'], $this->item(['name' => 'Dell 5420', 'number' => '7XK12', 'value' => '450.5']));
        $this->finance();

        $file = $this->export(self::URL);

        $this->assertSame([
            'النوع' => 'حاسوب', 'الاسم' => 'Dell 5420', 'الرقم' => '7XK12', 'القيمة' => 450.5,
            'الرقم الوظيفي' => $person->employee_number, 'الموظف' => $person->full_name, 'الإدارة' => 'المشاريع', 'القسم' => '', 'المكتب' => '',
            'منذ' => '2027-01-12', 'الحالة' => 'موقّعة', 'تاريخ التوقيع' => 'date:2027-01-20',
        ], $file['rows'][0]);
        $this->assertSame(['=Kia', '', 'قبل النظام', 'بانتظار التوقيع', ''], [
            $file['rows'][1]['الاسم'], $file['rows'][1]['القيمة'], $file['rows'][1]['منذ'], $file['rows'][1]['الحالة'], $file['rows'][1]['تاريخ التوقيع'],
        ]);
    }

    public function test_deductions(): void
    {
        $person = $this->leaver();
        $lost = $this->signed($person, ['status' => HandoverStatus::Lost], $this->item(['name' => 'iPhone 13', 'type' => ItemType::Phone]));
        $this->deduction($this->incident($lost, ['kind' => IncidentKind::Lost, 'value' => '450', 'happened_on' => '2027-01-15']), DeductionStatus::Waiting, ['amount' => '200']);
        $this->incident($this->signed($person), ['happened_on' => '2027-01-10']);
        $me = $this->finance();
        $this->deduction($this->incident($this->signed($me->employee)), DeductionStatus::Waiting);

        $file = $this->export(self::URL.'?tab=deductions');

        $this->assertCount(2, $file['rows']);
        $this->assertSame(['هاتف', 'iPhone 13', $person->full_name, 'فُقدت', 'date:2027-01-15', 450, 200, 'بانتظار المدير العام'], [
            $file['rows'][0]['النوع'], $file['rows'][0]['الاسم'], $file['rows'][0]['الموظف'], $file['rows'][0]['ما حدث'],
            $file['rows'][0]['اليوم'], $file['rows'][0]['القيمة'], $file['rows'][0]['الحسم'], $file['rows'][0]['الحالة'],
        ]);
        $this->assertSame(['', 'لم يُبَتّ فيه'], [$file['rows'][1]['الحسم'], $file['rows'][1]['الحالة']]);
        $this->assertNotContains($me->employee->full_name, array_column($file['rows'], 'الموظف'));
    }

    public function test_each_tab_has_its_title_and_its_rows(): void
    {
        foreach (range(1, 18) as $ignored) {
            $this->signed($this->leaver());
        }
        $this->item(['name' => 'متاح هنا']);
        $this->item(['name' => 'قديم هنا', 'state' => ItemState::Retired]);
        $this->finance();

        foreach ([
            'with_employees' => ['مع الموظفين', 18], 'unsigned' => ['لم يوقّع', 0], 'left' => ['مع من ترك العمل', 0], 'available' => ['متاح', 1],
            'lost'           => ['مفقود', 0], 'deductions' => ['حسومات', 0], 'retired' => ['خارج الاستعمال', 1],
        ] as $tab => [$title, $many]) {
            $file = $this->export(self::URL."?tab={$tab}&per_page=5&page=2");
            $this->assertContains(["العهد، {$title}"], $this->summaryOf($file), $tab);
            $this->assertContains(['العدد', $many], $this->summaryOf($file), $tab);
            $this->assertSame('العهد-'.str_replace(' ', '-', $title).'-2027-01-20.xlsx', $file['name']);
            $this->assertSame($many === 0 ? [] : $this->getJson("/api/custody?tab={$tab}&per_page=50")->json('data.*.name'), array_column($file['rows'], 'الاسم'));
        }
        $this->assertSame(['متاح', ''], [$this->export(self::URL.'?tab=available')['rows'][0]['الحالة'], $this->export(self::URL.'?tab=available')['rows'][0]['الموظف']]);
    }

    public function test_the_filters_and_the_record(): void
    {
        $unit = $this->unit('المشاريع');
        $person = $this->leaver(['department_id' => $unit->id]);
        $this->signed($person, [], $this->item(['name' => 'Kia Rio', 'type' => ItemType::Car]));
        $this->signed($this->leaver());
        $this->viewer(ScopeType::Unit, $unit->id);

        $file = $this->export(self::URL."?type=4&department_id={$unit->id}&search={$person->employee_number}");

        $this->assertSame(['Kia Rio'], array_column($file['rows'], 'الاسم'));
        foreach ([['النوع', 'سيارة'], ['الوحدة', 'المشاريع وما تحتها'], ['البحث', $person->employee_number], ['سيارة', 1]] as $line) {
            $this->assertContains($line, $this->summaryOf($file));
        }
        $this->assertStringContainsString('ضمن الوحدات المسموحة لمُصدِّر الملف.', $file['text']);
        $row = json_decode((string) DB::table('audit_logs')->where('event', 'hr_report_exported')->sole()->new_values, true);
        $this->assertSame(['custody', true], [$row['report'], $row['filters']['search']]);
        $this->assertArrayNotHasKey('rows', $row);
    }
}
