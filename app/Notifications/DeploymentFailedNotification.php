<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent once when a revision could not be prepared.
 *
 * The failure reason is already stored on the revision and shown in the app;
 * the mail exists so the owner learns without having to watch the tab. It
 * carries no token or secret — only the project, the reason, and a link back.
 */
class DeploymentFailedNotification extends Notification
{
    use Queueable;

    public function __construct(
        private string $projectName,
        private string $reason,
        private string $projectUrl,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Revisi gagal disiapkan pada '.$this->projectName)
            ->line('Kami tidak dapat menyiapkan revisi terbaru untuk proyek '.$this->projectName.'.')
            ->line('Alasan: '.$this->reason)
            ->action('Buka proyek', $this->projectUrl)
            ->line('Unggahan sebelumnya tidak diubah. Anda dapat mencoba mengunggah ulang.');
    }
}
