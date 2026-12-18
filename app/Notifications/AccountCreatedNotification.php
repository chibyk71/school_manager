<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Account-created notice. Never includes plaintext credentials.
 *
 * Provisioned accounts receive a one-time activation link (set password).
 * Active accounts receive a sign-in notice only.
 * Activation does not imply contact verification.
 */
class AccountCreatedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public User $user,
        public ?string $activationUrl = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Your school manager account')
            ->line('An authentication account was created for you.')
            ->line('Username: '.$this->user->username);

        if ($this->activationUrl !== null) {
            $mail->line('Your account is not yet active. Use the button below to choose a password and activate it.')
                ->line('This link is single-use and will expire.')
                ->action('Activate account', $this->activationUrl);
        } else {
            $mail->line('If a first sign-in password change is required, you will be guided after authenticating.')
                ->action('Sign in', url('/login'));
        }

        return $mail;
    }
}
