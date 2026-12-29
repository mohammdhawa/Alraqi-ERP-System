<?php

declare(strict_types=1);

namespace App\Modules\Performance\Controllers;

use App\Modules\Attendance\Support\AttendanceCalendar;
use App\Modules\Performance\Services\PerformanceVersions;
use App\Modules\Performance\Support\VersionStanding;

/** Answering with versions: which is in force today, and which may change. */
trait ShowsVersions
{
    private function standing(): VersionStanding
    {
        return new VersionStanding(app(AttendanceCalendar::class)->today(), app(PerformanceVersions::class)->closedThrough());
    }
}
