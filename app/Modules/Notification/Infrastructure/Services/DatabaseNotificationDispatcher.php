<?php

namespace App\Modules\Notification\Infrastructure\Services;

use App\Modules\Notification\Contracts\NotificationDispatcher;
use App\Modules\Notification\Infrastructure\Models\Notification;

final class DatabaseNotificationDispatcher implements NotificationDispatcher
{
    public function send(
        int $userId,
        string $category,
        string $title,
        ?string $body = null,
        ?array $data = null,
    ): void {
        Notification::query()->create([
            'user_id' => $userId,
            'category' => $category,
            'title' => $title,
            'body' => $body,
            'data' => $data,
            'read_at' => null,
            'push_status' => Notification::STATUS_SKIPPED,
        ]);
    }
}
