<?php

namespace App\Modules\Leave;

use App\Modules\Leave\Application\Support\LeaveAccess;
use App\Modules\Leave\Contracts\ApprovedLeaveDirectory;
use App\Modules\Leave\Contracts\ApprovedOvertimeDirectory;
use App\Modules\Leave\Contracts\PendingLeaveDirectory;
use App\Modules\Leave\Infrastructure\Services\EloquentApprovedLeaveDirectory;
use App\Modules\Leave\Infrastructure\Services\EloquentApprovedOvertimeDirectory;
use App\Modules\Leave\Infrastructure\Services\EloquentPendingLeaveDirectory;
use Illuminate\Support\ServiceProvider;

class LeaveServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(LeaveAccess::class, LeaveAccess::class);
        $this->app->bind(ApprovedOvertimeDirectory::class, EloquentApprovedOvertimeDirectory::class);
        $this->app->bind(ApprovedLeaveDirectory::class, EloquentApprovedLeaveDirectory::class);
        $this->app->bind(PendingLeaveDirectory::class, EloquentPendingLeaveDirectory::class);
    }
}
