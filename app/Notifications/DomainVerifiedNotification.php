<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent once when a custom host passes verification.
 *
 * Verification is asynchronous — it happens when the server can read the TXT
 * record — so the owner who was watching the pending state needs to be told it
 * completed.
 */
class DomainVerifiedNotification extends Notification
{
    use Queueable;

    public function __construct(private string $projectName, private string $host) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Domain '.$this->host.' terverifikasi')
            ->line('Host '.$this->host.' kini terverifikasi untuk proyek '.$this->projectName.'.')
            ->line('Konten disajikan melalui host tersebut selama proyek dipublikasikan dan tidak ditangguhkan.')
            ->line('Pastikan DNS mengarah ke ingress dan sertifikat TLS diterbitkan di reverse proxy.');
    }
}
