<?php

namespace App\Modules\Notification;

use App\Modules\Notification\Contracts\NotificationDispatcher;
use App\Modules\Notification\Infrastructure\Services\DatabaseNotificationDispatcher;
use Illuminate\Support\ServiceProvider;

class NotificationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(NotificationDispatcher::class, DatabaseNotificationDispatcher::class);
    }

    public function boot(): void {}
}
