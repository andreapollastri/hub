<?php

namespace App\Notifications;

use App\Models\Invitation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class Invited extends Notification
{
    /** @param list<string> $projects */
    public function __construct(private readonly string $link, private readonly string $by, private readonly array $projects) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        return (new MailMessage)
            ->subject($this->by.' invited you to Hub')
            ->line($this->by.' invited you to '.($this->projects === [] ? 'Hub' : implode(', ', $this->projects).' on Hub').', at '.$host.'.')
            ->line('Choose a password and your account is ready.')
            ->action('Accept the invitation', $this->link)
            ->line('The link works for '.Invitation::DAYS.' days, once. If you do not know who sent it, ignore it: nothing happens.');
    }
}
