<?php

namespace App\Notifications;

use App\Models\BackupRun;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the administrators, the first time a destination fails and not every
 * night after that.
 */
class BackupFailed extends Notification
{
    public function __construct(private readonly BackupRun $run) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->error()
            ->subject('Hub: '.($this->run->kind === BackupRun::TEST ? 'the test of the backups failed' : 'the backup failed').' ('.$this->run->destination->name.')')
            ->line(($this->run->kind === BackupRun::TEST ? 'The last backup could not be opened as a restore would.' : 'Hub could not save itself.').' What it says:')
            ->line((string) $this->run->message)
            ->action('Open the backups', url('/backups'))
            ->line('Hub tries again tonight. There is no other message about this destination until it works again.');
    }
}
