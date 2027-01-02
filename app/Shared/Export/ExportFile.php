<?php

declare(strict_types=1);

namespace App\Shared\Export;

/**
 * A report as it goes into Excel (its design §6.2): a summary to print, and
 * the whole table. Says what is in the file; ExportWriter knows how.
 */
final readonly class ExportFile
{
    /**
     * @param  string  $key  the report's name in the audit trail
     * @param  ?string  $period  what it covers; null for «as of now»
     * @param  bool  $wholeCompany  false when the reader's permission covers some units alone
     * @param  list<array{0: string, 1: string}>  $filters  in words
     * @param  list<array{0: string, 1: string|int|float|null}>  $totals
     * @param  list<array{title: string, head: list<string>, rows: list<list<string|int|float>>}>  $tables
     * @param  list<ExportColumn>  $columns
     * @param  list<mixed>  $rows
     * @param  bool  $countOnRecord  false where how many there are is itself not for every reader of the audit log
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $sheet,
        public string $fileName,
        public ?string $period,
        public bool $wholeCompany,
        public array $filters,
        public array $totals,
        public array $tables,
        public array $columns,
        public array $rows,
        public bool $countOnRecord = true,
    ) {}
}
