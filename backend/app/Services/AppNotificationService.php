<?php

namespace App\Services;

use App\Models\AppNotification;
use App\Models\User;

class AppNotificationService
{
    public function notify(
        User|int $user,
        string $type,
        string $title,
        string $message,
        ?string $actionUrl = null,
        array $data = [],
    ): AppNotification {
        return AppNotification::create([
            'user_id' => $user instanceof User ? $user->id : $user,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'action_url' => $actionUrl,
            'data' => $data,
        ]);
    }

    public function notifyAdmins(
        string $type,
        string $title,
        string $message,
        ?string $actionUrl = null,
        array $data = [],
    ): void {
        User::query()
            ->where('role', 'admin')
            ->where('is_active', true)
            ->get()
            ->each(fn (User $user) => $this->notify($user, $type, $title, $message, $actionUrl, $data));
    }
}
