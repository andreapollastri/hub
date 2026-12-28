<?php

namespace App\Notifications;

use App\Enums\NoticeTopic;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

/**
 * One email about one thing: a pull request, a pipeline, a project. The view
 * is not Markdown, because the words in it are of other people: a comment
 * must not be able to look like something Hub says.
 */
class News extends Notification
{
    /**
     * @param  list<array{subject: string, title: string, url: string, button: string, line: string, where?: string|null, quote?: string|null}>  $items  oldest first
     */
    public function __construct(public readonly string $about, public readonly NoticeTopic $topic, public readonly array $items) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $last = $this->items[count($this->items) - 1];
        $settings = route('notifications.edit');
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $thread = str_replace(':', '-', $this->about).'@'.($host ?: 'hub');

        return (new MailMessage)
            ->subject($last['subject'])
            ->view(['mail.news', 'mail.news-text'], [
                'title' => $last['title'], 'url' => $last['url'], 'button' => $last['button'], 'items' => $this->items,
                'why' => $this->topic->label(), 'settings' => $settings,
            ])
            // Mail programs put the emails about the same thing together
            ->withSymfonyMessage(function (Email $email) use ($thread, $settings): void {
                $email->getHeaders()->addTextHeader('In-Reply-To', '<'.$thread.'>');
                $email->getHeaders()->addTextHeader('References', '<'.$thread.'>');
                $email->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$settings.'>');
                $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
            });
    }
}
