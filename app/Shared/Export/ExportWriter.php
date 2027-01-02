<?php

declare(strict_types=1);

namespace App\Shared\Export;

use Carbon\CarbonInterface;
use DateTimeImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\AutoFilter;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Options\PageOrientation;
use OpenSpout\Writer\XLSX\Options\PageSetup;
use OpenSpout\Writer\XLSX\Options\PaperSize;
use OpenSpout\Writer\XLSX\Writer;
use Throwable;

/**
 * An ExportFile as the bytes of an `.xlsx`.
 *
 * EVERY CELL IS MADE HERE, BY ITS KIND. The library's own Cell::fromValue()
 * turns any text beginning with `=` into a formula, and employees type text.
 */
final class ExportWriter
{
    private const COMPANY = 'شركة الراقي';

    /** As many characters of columns as one sideways A4 can hold and still be read. */
    private const PAGE_WIDTH = 320;

    /** Keeps a date in an Arabic sentence the right way round. */
    private const LEFT_TO_RIGHT = "\u{200E}";

    /** $folder: where files are made; the system's temporary folder unless given. */
    public function __construct(private readonly ?string $folder = null) {}

    /** The library sets the page once for the whole file, so the summary is sideways too. */
    private function options(ExportFile $file, string $folder): Options
    {
        $options = new Options;
        $options->setTempFolder($folder);
        $options->setPageSetup(new PageSetup(PageOrientation::LANDSCAPE, PaperSize::A4, fitToHeight: 0, fitToWidth: $this->pagesWide($file)));

        return $options;
    }

    private function pagesWide(ExportFile $file): int
    {
        return max(1, (int) ceil(array_sum(array_map(static fn (ExportColumn $column): float => $column->width, $file->columns)) / self::PAGE_WIDTH));
    }

    /**
     * The library builds the sheets as plain files of its own and deletes them
     * only when it finishes, so each export has one folder, and the whole
     * folder goes, whatever happened: there is pay in it.
     */
    public function bytes(ExportFile $file, string $by, CarbonInterface $at): string
    {
        $folder = ($this->folder ?? sys_get_temp_dir()).DIRECTORY_SEPARATOR.'export-'.Str::uuid();
        File::makeDirectory($folder, 0700);
        $path = $folder.DIRECTORY_SEPARATOR.'report.xlsx';
        $writer = new Writer($this->options($file, $folder));

        try {
            $writer->openToFile($path);
            $this->summary($writer, $file, $by, $at->format('Y-m-d H:i'));
            $this->table($writer, $file);
            $writer->close();

            return (string) file_get_contents($path);
        } finally {
            try {
                $writer->close();   // lets go of its files after a failure; otherwise does nothing
            } catch (Throwable) {
                // The failure already on its way out is the one to hear about.
            }
            File::deleteDirectory($folder);
        }
    }

    private function summary(Writer $writer, ExportFile $file, string $by, string $at): void
    {
        $sheet = $writer->getCurrentSheet();
        $sheet->setName('الملخص');
        $sheet->setSheetView((new SheetView)->setRightToLeft(true));
        $sheet->setColumnWidth(36, 1);
        $sheet->setColumnWidth(14, ...range(2, 9));

        $bold = (new Style)->setFontBold();
        $line = fn (array $cells, ?Style $style = null) => $writer->addRow(new Row(array_map(fn (mixed $cell): Cell => $this->plain($cell, $style), $cells)));

        $line([self::COMPANY], (new Style)->setFontBold()->setFontSize(14));
        $line([$file->title], (new Style)->setFontBold()->setFontSize(13));
        $line([$file->period ?? "كما في {$at}"]);
        $line([]);
        if ($file->filters === []) {
            $line(['التصفية', 'بلا تصفية']);
        } else {
            $line(['التصفية'], $bold);
            foreach ($file->filters as $filter) {
                $line($filter);
            }
        }
        $line([]);
        $line(["صدّره {$by}، {$at}"]);
        if (! $file->wholeCompany) {
            $line(['ضمن الوحدات المسموحة لمُصدِّر الملف.'], $bold);
        }
        $line([]);
        $day = (new Style)->setFormat('yyyy-mm-dd');
        foreach ($file->totals as [$name, $value]) {
            $isDay = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
            $writer->addRow(new Row([$this->plain($name, null), $isDay ? $this->cell(ExportColumn::DATE, $value, $day) : $this->plain($value, null)]));
        }
        foreach ($file->tables as $table) {
            $line([]);
            $line([$table['title']], $bold);
            $line($table['head'], $bold);
            foreach ($table['rows'] as $row) {
                $line($row);
            }
        }
    }

    private function table(Writer $writer, ExportFile $file): void
    {
        $sheet = $writer->addNewSheetAndMakeItCurrent();
        // The library writes the name unquoted beside the repeated row, where
        // Excel takes a space for damage and offers to repair the file.
        $name = str_replace(' ', '_', $file->sheet);
        $sheet->setName($name);
        $sheet->setSheetView((new SheetView)->setRightToLeft(true)->setFreezeRow(2));
        // On pages side by side, whose row it is: the number and the name.
        $sheet->setPrintTitleRows(($this->pagesWide($file) > 1 ? "\$A:\$B,{$name}!" : '').'$1:$1');
        foreach ($file->columns as $index => $column) {
            $sheet->setColumnWidth($column->width, $index + 1);
        }

        $head = (new Style)->setFontBold()->setShouldWrapText()->setCellVerticalAlignment(CellVerticalAlignment::CENTER);
        $writer->addRow(new Row(array_map(static fn (ExportColumn $column): Cell => new StringCell($column->heading, $head), $file->columns)));

        $middle = (new Style)->setCellVerticalAlignment(CellVerticalAlignment::CENTER);
        $styles = [
            ExportColumn::TEXT   => (clone $middle)->setShouldWrapText(),
            ExportColumn::DATE   => (clone $middle)->setFormat('yyyy-mm-dd'),
            ExportColumn::NUMBER => $middle,
        ];
        foreach ($file->rows as $row) {
            $writer->addRow(new Row(array_map(
                fn (ExportColumn $column): Cell => $column->withholds($row) ? new StringCell(ExportColumn::WITHHELD, $styles[ExportColumn::TEXT]) : $this->cell($column->kind, $column->of($row), $styles[$column->kind]),
                $file->columns,
            )));
        }

        $sheet->setAutoFilter(new AutoFilter(0, 1, count($file->columns) - 1, count($file->rows) + 1));
    }

    private function cell(string $kind, mixed $value, Style $style): Cell
    {
        if ($value === null || $value === '') {
            return new EmptyCell(null, null);
        }

        return match ($kind) {
            ExportColumn::DATE   => new DateTimeCell(new DateTimeImmutable((string) $value), $style),
            ExportColumn::NUMBER => new NumericCell(is_int($value) ? $value : (float) $value, $style),
            default              => new StringCell((string) $value, $style),
        };
    }

    private function plain(mixed $value, ?Style $style): Cell
    {
        return is_int($value) || is_float($value) ? new NumericCell($value, $style) : new StringCell(
            (string) preg_replace('/\d{4}-\d{2}-\d{2}(?: \d{2}:\d{2})?/', self::LEFT_TO_RIGHT.'$0'.self::LEFT_TO_RIGHT, (string) $value),
            $style,
        );
    }
}
