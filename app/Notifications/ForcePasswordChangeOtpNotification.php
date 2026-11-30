<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Purpose-bound OTP for mandatory password replacement (non-MFA accounts).
 * Must not be confused with ordinary email-verification or password-recovery OTPs.
 */
class ForcePasswordChangeOtpNotification extends Notification
{
    use Queueable;

    public function __construct(public readonly string $code)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Password change verification code')
            ->line('Use this one-time code to confirm a required password change on your account.')
            ->line('Code: '.$this->code)
            ->line('This code expires shortly and is single-use.')
            ->line('If you did not request a password change, contact your administrator.');
    }
}
