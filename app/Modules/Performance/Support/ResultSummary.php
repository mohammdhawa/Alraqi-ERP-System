<?php

declare(strict_types=1);

namespace App\Modules\Performance\Support;

use App\Modules\Performance\Enums\Band;
use App\Modules\Performance\Enums\Criterion;
use App\Modules\Performance\Enums\NotIssuedReason;
use Illuminate\Support\Collection;

/**
 * A group's figures in a report (plan R4, R5): how many were evaluated, how
 * many issued, not issued (by reason) and still pending; the average result,
 * the spread of bands and the average of each criterion. For a whole year the
 * average and the bands are of each person's annual result.
 */
final class ResultSummary
{
    /**
     * @param  Collection<int, ResultRow>  $rows
     * @return array{evaluated: int, issued: int, pending: int, not_issued: array<int, int>, average: ?string, bands: array<int, int>, criteria: array<int, ?string>}
     */
    public static function of(Collection $rows, bool $year = false): array
    {
        $issued = $rows->where('state', ResultRow::ISSUED);
        $results = $year ? self::annual($issued) : $issued->map(static fn (ResultRow $row): float => (float) $row->result)->values()->all();

        $reasons = array_fill_keys(array_map(static fn (NotIssuedReason $reason): int => $reason->value, NotIssuedReason::cases()), 0);
        foreach ($rows->where('state', ResultRow::NOT_ISSUED) as $row) {
            if ($row->notIssuedReason !== null) {
                $reasons[$row->notIssuedReason->value]++;
            }
        }

        $bands = array_fill_keys(array_map(static fn (Band $band): int => $band->value, Band::cases()), 0);
        foreach ($results as $result) {
            $bands[Band::of($result)->value]++;
        }

        $criteria = [];
        foreach (Criterion::cases() as $criterion) {
            $scores = $issued->map(static fn (ResultRow $row): ?float => $row->criteria[$criterion->value] ?? null)->filter(static fn (?float $score): bool => $score !== null);
            $criteria[$criterion->value] = $scores->isEmpty() ? null : number_format($scores->sum() / $scores->count(), 2, '.', '');
        }

        return [
            'evaluated'  => $rows->count(),
            'issued'     => $issued->count(),
            'pending'    => $rows->where('state', ResultRow::PENDING)->count(),
            'not_issued' => $reasons,
            'average'    => AnnualResult::average($results),
            'bands'      => $bands,
            'criteria'   => $criteria,
        ];
    }

    /**
     * Each person's annual result over these issued rows of one year.
     *
     * @param  Collection<int, ResultRow>  $issued
     * @return list<float>
     */
    public static function annual(Collection $issued): array
    {
        return $issued->groupBy(static fn (ResultRow $row): int => $row->employee->id)
            ->map(static fn (Collection $own): float => (float) AnnualResult::average($own->map(static fn (ResultRow $row): float => (float) $row->result)->values()->all()))
            ->values()->all();
    }
}
