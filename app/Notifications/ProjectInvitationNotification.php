<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ProjectInvitationNotification extends Notification
{
    use Queueable;

    public function __construct(private string $projectName, private string $acceptUrl) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Undangan bergabung ke '.$this->projectName.' di Luncur')
            ->line('Anda diundang untuk berkolaborasi pada proyek '.$this->projectName.'.')
            ->action('Tinjau undangan', $this->acceptUrl)
            ->line('Tautan berlaku selama tujuh hari dan dapat dicabut oleh pemilik proyek.');
    }
}
