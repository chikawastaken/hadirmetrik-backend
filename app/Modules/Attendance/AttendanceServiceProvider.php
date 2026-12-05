<?php

namespace App\Modules\Attendance;

use App\Modules\Attendance\Contracts\AbsenceDirectory;
use App\Modules\Attendance\Contracts\AttendanceReportDirectory;
use App\Modules\Attendance\Contracts\LateArrivalDirectory;
use App\Modules\Attendance\Infrastructure\Services\EloquentAbsenceDirectory;
use App\Modules\Attendance\Infrastructure\Services\EloquentAttendanceReportDirectory;
use App\Modules\Attendance\Infrastructure\Services\EloquentLateArrivalDirectory;
use Illuminate\Support\ServiceProvider;

class AttendanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(LateArrivalDirectory::class, EloquentLateArrivalDirectory::class);
        $this->app->bind(AbsenceDirectory::class, EloquentAbsenceDirectory::class);
        $this->app->bind(AttendanceReportDirectory::class, EloquentAttendanceReportDirectory::class);
    }
}
