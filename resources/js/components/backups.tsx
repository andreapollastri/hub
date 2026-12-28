import { CopyButton } from '@/components/copy-button';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Input } from '@/components/ui/input';
import { urls } from '@/lib/hub';
import { type BackupRunInfo } from '@/types/hub';
import { router } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { useEffect, useState } from 'react';

const kinds = { backup: 'Backup', test: 'Test', restore: 'Restore' } as const;

const statuses = {
    queued: { label: 'Waiting', variant: 'outline' },
    running: { label: 'Running', variant: 'outline' },
    ok: { label: 'Done', variant: 'secondary' },
    warning: { label: 'Needs a look', variant: 'default' },
    failed: { label: 'Failed', variant: 'destructive' },
} as const;

export const kindOf = (run: BackupRunInfo) => kinds[run.kind];

export function RunStatus({ run }: { run: BackupRunInfo }) {
    return <Badge variant={statuses[run.status].variant}>{statuses[run.status].label}</Badge>;
}

/** "20261228-031700", the name of a backup, as the moment it was made. */
export function momentOf(name: string): number {
    const [, year, month, day, hour, minute, second] = /^(\d{4})(\d\d)(\d\d)-(\d\d)(\d\d)(\d\d)$/.exec(name) ?? [];

    return Date.UTC(Number(year), Number(month) - 1, Number(day), Number(hour), Number(minute), Number(second)) / 1000;
}

/** Follows what is running, and reads the page again when it is done. */
export function ActiveRuns({ runs }: { runs: BackupRunInfo[] }) {
    const [current, setCurrent] = useState(runs);
    const active = runs.some((run) => run.status === 'queued' || run.status === 'running');

    useEffect(() => setCurrent(runs.filter((run) => run.status === 'queued' || run.status === 'running').sort((a, b) => a.id - b.id)), [runs]);

    useEffect(() => {
        if (!active) {
            return;
        }

        const timer = setInterval(async () => {
            try {
                const response = await fetch(`${urls.backups()}/status`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

                if (!response.ok) {
                    return;
                }

                const next = ((await response.json()) as { runs: BackupRunInfo[] }).runs;
                setCurrent(next);

                if (next.length === 0) {
                    clearInterval(timer);
                    router.reload();
                }
            } catch {
                // The next one may do better
            }
        }, 2000);

        return () => clearInterval(timer);
    }, [active]);

    if (!active || current.length === 0) {
        return null;
    }

    return (
        <Alert role="status">
            <LoaderCircle className="size-4 animate-spin" aria-hidden />
            <AlertTitle>You can leave this page: it goes on by itself</AlertTitle>
            <AlertDescription>
                <ul className="mt-2 grid gap-3">
                    {current.map((run) => (
                        <li key={run.id} className="grid gap-1.5">
                            <p className="flex flex-wrap justify-between gap-x-4">
                                <span>
                                    <span className="font-medium">
                                        {kinds[run.kind]}, {run.destination}
                                    </span>
                                    {': '}
                                    {run.status === 'queued' ? 'waiting for its turn' : (run.message ?? 'starting')}
                                </span>
                                {run.total > 0 && (
                                    <span className="tabular-nums">
                                        {run.done} of {run.total}
                                    </span>
                                )}
                            </p>
                            {run.total > 0 && (
                                <div
                                    className="bg-muted h-1.5 overflow-hidden rounded-full"
                                    role="progressbar"
                                    aria-valuemin={0}
                                    aria-valuemax={run.total}
                                    aria-valuenow={run.done}
                                    aria-label={`${kinds[run.kind]}, ${run.destination}`}
                                >
                                    <div
                                        className="bg-primary h-full rounded-full transition-[width]"
                                        style={{ width: `${(100 * run.done) / run.total}%` }}
                                    />
                                </div>
                            )}
                        </li>
                    ))}
                </ul>
            </AlertDescription>
        </Alert>
    );
}

/** A line to copy: a command, or a key. */
export function CopyLine({ title, text }: { title: string; text: string }) {
    return (
        <div className="grid gap-2">
            <p className="text-sm">{title}</p>
            <div className="flex gap-2">
                <Input readOnly value={text} aria-label={title} className="min-w-0 flex-1 font-mono text-[13px]" onFocus={(e) => e.target.select()} />
                <CopyButton text={text} />
            </div>
        </div>
    );
}
