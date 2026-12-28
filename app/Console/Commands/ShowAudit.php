<?php

namespace App\Console\Commands;

use App\Enums\AuditAction;
use App\Models\AuditEvent;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;

class ShowAudit extends Command
{
    protected $signature = 'hub:audit
        {--person= : Only what this e-mail address did, or was tried with it}
        {--project= : Only this project, by its slug}
        {--action= : Only this action, such as account.sign_in_failed or code.force_pushed}
        {--days=7 : How far back to look}
        {--json : One JSON object a line, for another program}';

    protected $description = 'The security log of the whole Hub: sign-ins, tokens, keys, members, pushes';

    public function handle(): int
    {
        $action = $this->option('action');

        if ($action !== null && AuditAction::tryFrom($action) === null) {
            $this->error('There is no such action. They are: '.implode(', ', array_column(AuditAction::cases(), 'value')));

            return self::FAILURE;
        }

        $events = AuditEvent::with(['user:id,email', 'project:id,slug', 'repository:id,slug'])
            ->where('created_at', '>=', now()->subDays(max(1, (int) $this->option('days'))))
            ->when($action, fn ($query) => $query->where('action', $action))
            ->when($this->option('person'), fn ($query, string $email) => $query->where(fn ($either) => $either
                ->whereRelation('user', 'email', strtolower($email))->orWhere('subject', strtolower($email))))
            ->when($this->option('project'), fn ($query, string $slug) => $query->whereRelation('project', 'slug', $slug))
            ->orderBy('id');

        foreach ($events->lazy(500) as $event) {
            $where = implode('/', array_filter([$event->project?->slug, $event->repository?->slug])) ?: $event->about;

            $this->output->writeln($this->option('json')
                ? (string) json_encode([
                    'time' => $event->created_at->toIso8601String(), 'action' => $event->action->value, 'person' => $event->user?->email ?? $event->actor, 'on' => $where,
                    'subject' => $event->subject, 'details' => $event->details, 'door' => $event->door, 'ip' => $event->ip, 'agent' => $event->agent,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : implode('  ', array_filter([
                    $event->created_at->format('Y-m-d H:i:s'), str_pad($event->action->label(), 34), $event->user?->email ?? $event->actor ?? '-', $where, $event->subject,
                    '('.implode(', ', array_filter([AuditEvent::DOORS[$event->door] ?? $event->door, $event->ip])).')',
                ])), OutputInterface::OUTPUT_RAW);
        }

        return self::SUCCESS;
    }
}
