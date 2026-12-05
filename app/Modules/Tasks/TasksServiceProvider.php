<?php

namespace App\Modules\Tasks;

use App\Modules\Tasks\Application\Support\TaskAccess;
use App\Modules\Tasks\Contracts\PendingTaskReviewDirectory;
use App\Modules\Tasks\Infrastructure\Services\EloquentPendingTaskReviewDirectory;
use Illuminate\Support\ServiceProvider;

class TasksServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(TaskAccess::class, TaskAccess::class);
        $this->app->bind(PendingTaskReviewDirectory::class, EloquentPendingTaskReviewDirectory::class);
    }
}
