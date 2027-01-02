<?php

declare(strict_types=1);

namespace App\Modules\Custody\Exports;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Auth\Models\User;
use App\Modules\Custody\Enums\CustodyTab;
use App\Modules\Custody\Enums\ItemType;
use App\Modules\Custody\Models\CustodyHandover;
use App\Modules\Custody\Models\CustodyIncident;
use App\Modules\Custody\Models\CustodyItem;
use App\Modules\Custody\Services\CustodyPage;
use App\Modules\Custody\Support\CustodyReach;
use App\Modules\Departments\Support\UnitPath;
use App\Modules\HR\Exports\UnitColumns;
use App\Modules\HR\Support\PeopleFilterWords;
use App\Shared\Export\ExportColumn;
use App\Shared\Export\ExportFile;
use Closure;
use Illuminate\Support\Carbon;

/** العهد — the custody page as a file (custody design §12): the tab as it stands, all pages of it. */
final class CustodyExport
{
    public function __construct(
        private readonly CustodyPage $page,
        private readonly AttendanceCalendar $calendar,
    ) {}

    /** @param  array<string, mixed>  $filters  validated */
    public function file(User $reader, CustodyTab $tab, array $filters): ExportFile
    {
        $rows = $this->page->whole($reader, $tab, $filters)->all();
        $units = UnitPath::load();
        $reach = CustodyReach::scope($reader);
        $words = PeopleFilterWords::of($filters, $reach);
        if (isset($filters['type'])) {
            array_unshift($words, ['النوع', ItemType::from((int) $filters['type'])->label()]);
        }

        return new ExportFile(
            key: 'custody',
            title: "العهد، {$tab->label()}",
            sheet: 'العهد',
            fileName: 'العهد-'.str_replace(' ', '-', $tab->label())."-{$this->calendar->today()}.xlsx",
            period: null,
            wholeCompany: $reach->isUnrestricted(),
            filters: $words,
            totals: [['العدد', count($rows)]],
            tables: [self::byType($rows)],
            columns: $tab === CustodyTab::Deductions ? self::happened($units) : $this->items($units),
            rows: $rows,
            countOnRecord: false,   // it would tell someone of a loss of theirs
        );
    }

    /** @return list<ExportColumn> */
    private function items(UnitPath $units): array
    {
        $of = static fn (Closure $read): Closure => static function (CustodyItem $item) use ($read): mixed {
            $handover = $item->holding();

            return $handover === null ? null : $read($handover);
        };

        return [
            ExportColumn::text('النوع', static fn (CustodyItem $item): string => $item->type->label()),
            ExportColumn::text('الاسم', static fn (CustodyItem $item): string => $item->name, 28),
            ExportColumn::text('الرقم', static fn (CustodyItem $item): ?string => $item->number, 20),
            ExportColumn::number('القيمة', static fn (CustodyItem $item): ?float => $item->value === null ? null : (float) $item->value),
            ExportColumn::text('الرقم الوظيفي', $of(static fn (CustodyHandover $one): string => $one->employee->employee_number)),
            ExportColumn::text('الموظف', $of(static fn (CustodyHandover $one): string => $one->employee->full_name), 28),
            ...UnitColumns::of($units, $of(static fn (CustodyHandover $one): mixed => $one->employee->department_id)),
            // Text, since it is not always a day.
            ExportColumn::text('منذ', $of(static fn (CustodyHandover $one): string => $one->handed_on?->toDateString() ?? 'قبل النظام'), 13),
            ExportColumn::text('الحالة', static fn (CustodyItem $item): string => $item->holding()?->status->label() ?? $item->state->label()),
            ExportColumn::date('تاريخ التوقيع', $of(fn (CustodyHandover $one): ?string => $this->dayOf($one->signed_at))),
        ];
    }

    /** @return list<ExportColumn> */
    private static function happened(UnitPath $units): array
    {
        return [
            ExportColumn::text('النوع', static fn (CustodyIncident $one): string => $one->handover->item->type->label()),
            ExportColumn::text('الاسم', static fn (CustodyIncident $one): string => $one->handover->item->name, 28),
            ExportColumn::text('الموظف', static fn (CustodyIncident $one): string => $one->handover->employee->full_name, 28),
            ...UnitColumns::of($units, static fn (CustodyIncident $one): mixed => $one->handover->employee->department_id),
            ExportColumn::text('ما حدث', static fn (CustodyIncident $one): string => $one->kind->label()),
            ExportColumn::date('اليوم', static fn (CustodyIncident $one): string => $one->happened_on->toDateString()),
            ExportColumn::number('القيمة', static fn (CustodyIncident $one): float => (float) $one->value),
            ExportColumn::number('الحسم', static fn (CustodyIncident $one): ?float => $one->liveDeduction === null ? null : (float) $one->liveDeduction->amount),
            ExportColumn::text('الحالة', static fn (CustodyIncident $one): string => $one->liveDeduction?->status->label() ?? 'لم يُبَتّ فيه', 20),
        ];
    }

    /**
     * @param  list<CustodyItem|CustodyIncident>  $rows
     * @return array{title: string, head: list<string>, rows: list<list<string|int>>} the largest first
     */
    private static function byType(array $rows): array
    {
        $many = collect($rows)
            ->countBy(static fn (CustodyItem|CustodyIncident $one): string => ($one instanceof CustodyItem ? $one : $one->handover->item)->type->label())
            ->sortDesc();

        return [
            'title' => 'حسب النوع',
            'head'  => ['النوع', 'العدد'],
            'rows'  => $many->map(static fn (int $count, string $type): array => [$type, $count])->values()->all(),
        ];
    }

    private function dayOf(?Carbon $moment): ?string
    {
        return $moment?->copy()->setTimezone($this->calendar->timezone())->toDateString();
    }
}
