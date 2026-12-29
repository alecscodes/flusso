<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * "This account is short or at its threshold", kept in the database only
 * (the app sends no mail to users).
 */
class LiquidityAlert extends Notification
{
    /**
     * Create a new notification instance.
     */
    public function __construct(
        public string $kind,
        public string $message,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array{kind: string, message: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'message' => $this->message,
        ];
    }
}
