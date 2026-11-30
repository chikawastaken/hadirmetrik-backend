<?php

namespace App\Modules\Notification\Contracts;

/**
 * Published contract: create an in-app notification for a user.
 */
interface NotificationDispatcher
{
    /**
     * @param  array<string, mixed>|null  $data
     */
    public function send(
        int $userId,
        string $category,
        string $title,
        ?string $body = null,
        ?array $data = null,
    ): void;
}
