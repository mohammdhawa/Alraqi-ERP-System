<?php

declare(strict_types=1);

namespace App\Modules\Scheduling\Models;

use App\Modules\Auth\Models\User;
use App\Shared\Traits\HasAuditLog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * An official holiday, kept by HR (tasks design §10). It is read through the
 * schedule resolver: on its dates a schedule that observes holidays has no
 * shift. Nothing stored is re-derived when one is added or removed.
 *
 * @property string $name
 * @property Carbon $starts_on
 * @property Carbon $ends_on
 */
class OfficialHoliday extends Model
{
    use HasAuditLog;
    use SoftDeletes;

    public const MAX_DAYS = 31;

    protected $fillable = ['name', 'starts_on', 'ends_on', 'created_by'];

    protected function casts(): array
    {
        return [
            'starts_on' => 'date',
            'ends_on'   => 'date',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Holidays touching [from, to].
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOverlapping(Builder $query, string $from, string $to): Builder
    {
        return $query->whereDate('starts_on', '<=', $to)->whereDate('ends_on', '>=', $from);
    }

    /**
     * Every date in [from, to] a live holiday covers → its name.
     *
     * @return array<string, string>
     */
    public static function datesBetween(string $from, string $to): array
    {
        $dates = [];
        foreach (self::query()->overlapping($from, $to)->orderBy('starts_on')->get() as $holiday) {
            $day = CarbonImmutable::parse(max($from, $holiday->starts_on->toDateString()));
            $last = min($to, $holiday->ends_on->toDateString());
            for (; $day->toDateString() <= $last; $day = $day->addDay()) {
                $dates[$day->toDateString()] = $holiday->name;
            }
        }
        ksort($dates);

        return $dates;
    }

    /** Inclusive count of days. */
    public function days(): int
    {
        return (int) $this->starts_on->diffInDays($this->ends_on) + 1;
    }
}
