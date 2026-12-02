<?php

namespace App\Modules\Attendance;

use App\Modules\Attendance\Contracts\LateArrivalDirectory;
use App\Modules\Attendance\Infrastructure\Services\EloquentLateArrivalDirectory;
use Illuminate\Support\ServiceProvider;

class AttendanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(LateArrivalDirectory::class, EloquentLateArrivalDirectory::class);
    }
}
