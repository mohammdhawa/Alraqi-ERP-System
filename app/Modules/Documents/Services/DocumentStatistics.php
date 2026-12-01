<?php

declare(strict_types=1);

namespace App\Modules\Documents\Services;

use App\Modules\Documents\Enums\DocumentStatus;
use App\Modules\Documents\Models\Document;
use App\Modules\Documents\Resources\DocumentResource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * The administrator's figures over every live document (round I.8): by
 * status, created per month over the last twelve, and the latest. Deleted
 * documents count nowhere.
 */
final class DocumentStatistics
{
    public const MONTHS = 12;

    public const LATEST = 10;

    private const TIMEZONE = 'Asia/Damascus';

    /**
     * @return array{total: int, by_status: list<array{value: int, label: string, count: int}>, by_month: list<array{month: string, created: int}>, latest: Collection<int, Document>}
     */
    public function summary(CarbonImmutable $now): array
    {
        $counts = Document::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $byStatus = array_map(static fn (DocumentStatus $status): array => [
            'value' => $status->value,
            'label' => $status->label(),
            'count' => (int) ($counts[$status->value] ?? 0),
        ], DocumentStatus::cases());

        return [
            'total'     => array_sum(array_column($byStatus, 'count')),
            'by_status' => $byStatus,
            'by_month'  => $this->byMonth($now->setTimezone(self::TIMEZONE)),
            'latest'    => Document::query()
                ->with(DocumentResource::RELATIONS)
                ->orderByDesc('id')
                ->limit(self::LATEST)
                ->get(),
        ];
    }

    /**
     * `created_at` is stored in the application's time zone, Damascus, so
     * its first seven characters are the Damascus month.
     *
     * @return list<array{month: string, created: int}>
     */
    private function byMonth(CarbonImmutable $now): array
    {
        $first = $now->startOfMonth()->subMonths(self::MONTHS - 1);

        $created = Document::query()
            ->where('created_at', '>=', $first)
            ->selectRaw('substr(created_at, 1, 7) as month, count(*) as aggregate')
            ->groupBy('month')
            ->pluck('aggregate', 'month');

        $months = [];
        for ($month = $first; count($months) < self::MONTHS; $month = $month->addMonth()) {
            $key = $month->format('Y-m');
            $months[] = ['month' => $key, 'created' => (int) ($created[$key] ?? 0)];
        }

        return $months;
    }
}
