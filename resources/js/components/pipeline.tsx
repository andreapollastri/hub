import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';
import { type PipelineStatus } from '@/types/hub';
import { Ban, Check, CircleDashed, Clock, LoaderCircle, Minus, X, type LucideIcon } from 'lucide-react';

const statuses: Record<PipelineStatus, { label: string; icon: LucideIcon; tone: string; spin?: boolean }> = {
    queued: { label: 'Queued', icon: Clock, tone: 'text-muted-foreground' },
    pending: { label: 'Pending', icon: CircleDashed, tone: 'text-muted-foreground' },
    running: { label: 'Running', icon: LoaderCircle, tone: 'text-blue-600 dark:text-blue-400', spin: true },
    passed: { label: 'Passed', icon: Check, tone: 'text-emerald-600 dark:text-emerald-400' },
    failed: { label: 'Failed', icon: X, tone: 'text-red-600 dark:text-red-400' },
    canceled: { label: 'Canceled', icon: Ban, tone: 'text-muted-foreground' },
    skipped: { label: 'Skipped', icon: Minus, tone: 'text-muted-foreground' },
};

/** True while a run, a job or a step may still change. */
export const isActive = (status: PipelineStatus): boolean => status === 'queued' || status === 'pending' || status === 'running';

/** The icon of a status alone, with its name for screen readers. */
export function StatusIcon({ status, className }: { status: PipelineStatus; className?: string }) {
    const { icon: Icon, tone, spin, label } = statuses[status];

    return <Icon role="img" aria-label={label} className={cn('size-4 shrink-0', tone, spin && 'animate-spin', className)} />;
}

export function StatusBadge({ status, label }: { status: PipelineStatus; label?: string }) {
    const { icon: Icon, tone, spin } = statuses[status];

    return (
        <Badge variant="outline" className={cn('gap-1.5 font-medium whitespace-nowrap', tone)}>
            <Icon aria-hidden="true" className={cn('size-3.5', spin && 'animate-spin')} />
            {label ?? statuses[status].label}
        </Badge>
    );
}
