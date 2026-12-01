<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Account-created notice. Never includes plaintext credentials.
 * Activation and first-login password setup use the existing provisional /
 * force-password-change flows — not email-delivered secrets.
 */
class AccountCreatedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public User $user,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your school manager account')
            ->line('An authentication account was created for you.')
            ->line('Username: '.$this->user->username)
            ->line('If a first sign-in password change is required, you will be guided after authenticating.')
            ->action('Sign in', url('/login'));
    }
}
