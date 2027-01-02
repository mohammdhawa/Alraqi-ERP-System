<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use App\Shared\Export\ExportColumn;
use App\Shared\Export\ExportFile;
use App\Shared\Export\ExportWriter;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ExportWriterTest extends TestCase
{
    use ReadsExports;

    /** @param  array<string, mixed>  $with */
    private function bytes(array $with = []): string
    {
        $file = new ExportFile(...[
            'key'          => 'test',
            'title'        => 'تقرير تجريبي',
            'sheet'        => 'تقرير تجريبي',
            'fileName'     => 'تقرير.xlsx',
            'period'       => null,
            'wholeCompany' => true,
            'filters'      => [],
            'totals'       => [['العدد', 2]],
            'tables'       => [],
            'columns'      => [ExportColumn::text('النص', static fn (mixed $row): mixed => $row)],
            'rows'         => [],
            ...$with,
        ]);

        return (new ExportWriter)->bytes($file, 'سارة', Carbon::parse('2026-06-15 10:05:00'));
    }

    public function test_text_stays_text(): void
    {
        $texts = ['=1+1', '+963944000111', '-5', '@a', '0944000111', '1234567890123456', '<b>&"', "سطر\nآخر", '0'];
        $bytes = $this->bytes(['rows' => $texts, 'filters' => [['البحث', '=2+2']]]);

        $this->assertSame($texts, array_column($this->workbook($bytes)['rows'], 'النص'));
        foreach (['xl/worksheets/sheet1.xml', 'xl/worksheets/sheet2.xml'] as $sheet) {
            $this->assertStringContainsString('<sheetData>', $this->xml($bytes, $sheet));
            $this->assertStringNotContainsString('<f>', $this->xml($bytes, $sheet));
        }
    }

    public function test_dates_and_numbers_are_real(): void
    {
        $row = ['day' => '2026-06-05', 'count' => 12, 'rate' => 97.5, 'yes' => true, 'no' => false];
        $of = static fn (string $key): \Closure => static fn (array $one): mixed => $one[$key] ?? null;
        $book = $this->workbook($this->bytes([
            'columns' => [
                ExportColumn::date('اليوم', $of('day')),
                ExportColumn::number('العدد', $of('count')),
                ExportColumn::number('النسبة', $of('rate')),
                ExportColumn::yesNo('نعم', $of('yes')),
                ExportColumn::yesNo('لا', $of('no')),
                ExportColumn::text('الآخر', $of('last')),
            ],
            'rows' => [$row, ['last' => 'x']],
        ]));

        $this->assertSame(['اليوم' => 'date:2026-06-05', 'العدد' => 12, 'النسبة' => 97.5, 'نعم' => 'نعم', 'لا' => 'لا', 'الآخر' => ''], $book['rows'][0]);
        $this->assertSame(['اليوم' => '', 'العدد' => '', 'النسبة' => '', 'نعم' => '', 'لا' => '', 'الآخر' => 'x'], $book['rows'][1]);
    }

    public function test_a_row_out_of_reach_says_so(): void
    {
        $asked = [];
        $column = ExportColumn::number('الراتب', static function (int $row) use (&$asked): int {
            $asked[] = $row;

            return $row;
        })->onlyWhere(static fn (int $row): bool => $row > 1);

        $this->assertSame(['غير متاح لك', 2], array_column($this->workbook($this->bytes(['columns' => [$column], 'rows' => [1, 2]]))['rows'], 'الراتب'));
        $this->assertSame([2], $asked);
    }

    public function test_an_empty_list_is_a_file_with_headings(): void
    {
        $book = $this->workbook($this->bytes());

        $this->assertSame(['النص'], $book['head']);
        $this->assertSame([], $book['rows']);
    }

    public function test_the_summary_says_what_it_is(): void
    {
        $lines = fn (array $with = []): array => array_values(array_filter(
            array_map(static fn (array $row): string => implode(' | ', array_filter($row, static fn (mixed $cell): bool => $cell !== '')), $this->workbook($this->bytes($with))['summary']),
        ));

        $this->assertSame([
            'شركة الراقي', 'تقرير تجريبي', 'كما في 2026-06-15 10:05', 'التصفية | بلا تصفية', 'صدّره سارة، 2026-06-15 10:05', 'العدد | 2',
        ], $lines());
        $this->assertSame([
            'شركة الراقي', 'تقرير تجريبي', 'من 2026-06-01 إلى 2026-06-30',
            'التصفية', 'الوحدة | المشاريع وما تحتها', 'البحث | أحمد',
            'صدّره سارة، 2026-06-15 10:05', 'ضمن الوحدات المسموحة لمُصدِّر الملف.', 'العدد | 2',
            'حسب النوع', 'النوع | العدد', 'مثبت | 2',
        ], $lines([
            'period'       => 'من 2026-06-01 إلى 2026-06-30',
            'wholeCompany' => false,
            'filters'      => [['الوحدة', 'المشاريع وما تحتها'], ['البحث', 'أحمد']],
            'tables'       => [['title' => 'حسب النوع', 'head' => ['النوع', 'العدد'], 'rows' => [['مثبت', 2]]]],
        ]));
    }

    public function test_it_is_set_up_to_be_read_and_printed(): void
    {
        $bytes = $this->bytes(['columns' => array_map(static fn (int $n): ExportColumn => ExportColumn::text("ع{$n}", static fn (): string => 'x'), range(1, 3)), 'rows' => [1, 2]]);
        $summary = $this->xml($bytes, 'xl/worksheets/sheet1.xml');
        $table = $this->xml($bytes, 'xl/worksheets/sheet2.xml');

        foreach ([$summary, $table] as $sheet) {
            $this->assertStringContainsString('rightToLeft="true"', $sheet);
            $this->assertMatchesRegularExpression('/<pageSetup orientation="landscape" paperSize="9" fitToHeight="0" fitToWidth="1"/', $sheet);
        }
        $this->assertStringContainsString('<autoFilter ref="A1:C3"/>', $table);
        $this->assertMatchesRegularExpression('/<pane [^>]*ySplit="1"[^>]*state="frozen"/', $table);
        // The library writes this name without quotes, so it may hold no space.
        $this->assertStringContainsString('localSheetId="1">تقرير_تجريبي!$1:$1<', $this->xml($bytes, 'xl/workbook.xml'));
        $this->assertSame(['الملخص', 'تقرير_تجريبي'], $this->workbook($bytes)['sheets']);
    }

    /** Excel turns 2026-06-01 after an Arabic word into 01-06-2026. */
    public function test_a_date_in_a_sentence_keeps_its_order(): void
    {
        $bytes = $this->bytes(['period' => 'من 2026-06-01 إلى 2026-06-30', 'filters' => [['تاريخ التعيين', 'من 2026-01-01']]]);

        $strings = $this->xml($bytes, 'xl/sharedStrings.xml').$this->xml($bytes, 'xl/worksheets/sheet1.xml');
        $mark = "\u{200E}";
        foreach (["من {$mark}2026-06-01{$mark} إلى {$mark}2026-06-30{$mark}", "من {$mark}2026-01-01{$mark}", "صدّره سارة، {$mark}2026-06-15 10:05{$mark}"] as $text) {
            $this->assertStringContainsString($text, $strings);
        }
    }

    public function test_long_text_wraps_rather_than_being_cut(): void
    {
        $bytes = $this->bytes(['rows' => ['ملاحظة طويلة']]);

        preg_match('/<c r="A2" s="(\d+)"/', $this->xml($bytes, 'xl/worksheets/sheet2.xml'), $cell);
        preg_match('/<cellXfs.*<\/cellXfs>/s', $this->xml($bytes, 'xl/styles.xml'), $styles);
        preg_match_all('/<xf .*?(?:<\/xf>|\/>)/s', $styles[0], $each);
        $this->assertStringContainsString('wrapText="1"', $each[0][(int) $cell[1]]);
    }

    /** At one page wide, forty-nine columns cannot be read. */
    public function test_a_very_wide_table_prints_side_by_side(): void
    {
        $columns = static fn (int $many): array => array_map(static fn (int $n): ExportColumn => ExportColumn::text("ع{$n}", static fn (): string => 'x', 20), range(1, $many));
        $wide = $this->bytes(['columns' => $columns(40), 'rows' => [1]]);

        $this->assertStringContainsString('fitToWidth="3"', $this->xml($wide, 'xl/worksheets/sheet2.xml'));
        $this->assertStringContainsString('>تقرير_تجريبي!$A:$B,تقرير_تجريبي!$1:$1<', $this->xml($wide, 'xl/workbook.xml'));
        $this->assertStringContainsString('fitToWidth="1"', $this->xml($this->bytes(['columns' => $columns(16), 'rows' => [1]]), 'xl/worksheets/sheet2.xml'));
    }
}
