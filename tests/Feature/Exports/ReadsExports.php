<?php

declare(strict_types=1);

namespace Tests\Feature\Exports;

use DateTimeInterface;
use OpenSpout\Reader\XLSX\Reader;
use ZipArchive;

/** Reads an exported file back, as the person who opens it would. */
trait ReadsExports
{
    /**
     * @return array{summary: list<list<mixed>>, head: list<string>, rows: list<array<string, mixed>>, text: string, name: string, sheets: list<string>}
     */
    protected function export(string $url): array
    {
        $response = $this->get($url)->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        preg_match("/filename\\*=utf-8''([^;]+)/", (string) $response->headers->get('Content-Disposition'), $name);

        return ['name' => rawurldecode($name[1] ?? '')] + $this->workbook((string) $response->getContent());
    }

    /** @return array{summary: list<list<mixed>>, head: list<string>, rows: list<array<string, mixed>>, text: string, sheets: list<string>} */
    protected function workbook(string $bytes): array
    {
        $sheets = $this->opened($bytes, static function (string $path): array {
            $reader = new Reader;
            $reader->open($path);
            $sheets = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                $sheets[$sheet->getName()] = [];
                foreach ($sheet->getRowIterator() as $row) {
                    $sheets[$sheet->getName()][] = array_map(
                        // The mark that keeps a date in an Arabic sentence the right way round.
                        static fn (mixed $value): mixed => $value instanceof DateTimeInterface ? 'date:'.$value->format('Y-m-d') : (is_string($value) ? str_replace("\u{200E}", '', $value) : $value),
                        $row->toArray(),
                    );
                }
            }
            $reader->close();

            return $sheets;
        });

        $this->assertCount(2, $sheets);
        [$summary, $table] = array_values($sheets);
        $head = array_shift($table);

        return [
            'summary' => $summary,
            'head'    => $head,
            'rows'    => array_map(static fn (array $row): array => array_combine($head, array_pad($row, count($head), '')), $table),
            'text'    => implode("\n", array_map(static fn (mixed $value): string => (string) $value, array_merge(...$summary, ...$table, ...[$head]))),
            'sheets'  => array_keys($sheets),
        ];
    }

    /**
     * A summary's rows without their empty cells.
     *
     * @param  array{summary: list<list<mixed>>}  $file
     * @return list<list<mixed>>
     */
    protected function summaryOf(array $file): array
    {
        return array_map(static fn (array $row): array => array_values(array_filter($row, static fn (mixed $cell): bool => $cell !== '')), $file['summary']);
    }

    /** One file inside the workbook: how the sheet is set up, which the reader does not say. */
    protected function xml(string $bytes, string $part): string
    {
        return $this->opened($bytes, static function (string $path) use ($part): string {
            $zip = new ZipArchive;
            $zip->open($path);
            $xml = (string) $zip->getFromName($part);
            $zip->close();

            return $xml;
        });
    }

    private function opened(string $bytes, callable $read): mixed
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'read');
        file_put_contents($path, $bytes);

        try {
            return $read($path);
        } finally {
            @unlink($path);
        }
    }
}
