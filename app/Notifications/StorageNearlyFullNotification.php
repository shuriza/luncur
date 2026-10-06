<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent once when an account first crosses the storage warning threshold.
 *
 * Deliberately a warning, not an action: nothing is deleted, and the account
 * keeps working until the hard limit is reached. The marker on the account is
 * what keeps this from repeating on every revision.
 */
class StorageNearlyFullNotification extends Notification
{
    use Queueable;

    public function __construct(private float $percent) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Penyimpanan akun hampir penuh')
            ->line('Akun Anda telah memakai sekitar '.number_format($this->percent, 0, ',', '.').'% dari kuota penyimpanan.')
            ->line('Anda masih dapat mengunggah selama kuota belum habis. Bila sudah habis, unggahan baru akan ditolak.')
            ->action('Kelola penyimpanan', url('/storage'))
            ->line('Kosongkan sampah atau hapus revisi lama untuk membebaskan ruang.');
    }
}
