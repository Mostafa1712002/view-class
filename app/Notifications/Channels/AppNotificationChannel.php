<?php

namespace App\Notifications\Channels;

use App\Models\Notification;

class AppNotificationChannel
{
    public function send($notifiable, $notification)
    {
        $d = $notification->toArray($notifiable);

        Notification::create([
            'user_id' => $notifiable->id,
            'type' => $d['type'],
            'title' => $d['title'],
            'body' => $d['message'],
            'color' => $d['color'] ?? 'info',
            'action_url' => $d['url'] ?? null,
            'data' => collect($d)->except(['type', 'title', 'message', 'color', 'url'])->all(),
        ]);
    }
}
