import { Badge } from '@/components/ui/badge';
import { plural } from '@/lib/hub';
import { cn } from '@/lib/utils';
import { type Ecosystem, type PackageSummary, type Severity, type VerdictStatus } from '@/types/hub';
import { ArrowUpRight, Ban, Check, Clock, ShieldAlert, type LucideIcon } from 'lucide-react';

const tones = {
    good: 'text-emerald-600 dark:text-emerald-400',
    wait: 'text-amber-600 dark:text-amber-400',
    bad: 'text-red-600 dark:text-red-400',
    quiet: 'text-muted-foreground',
};

const verdicts: Record<VerdictStatus, { label: string; icon: LucideIcon; tone: string }> = {
    allowed: { label: 'Served', icon: Check, tone: tones.good },
    held: { label: 'Waiting', icon: Clock, tone: tones.wait },
    blocked: { label: 'Refused', icon: Ban, tone: tones.bad },
};

const severities: Record<Severity, string> = {
    low: tones.quiet,
    medium: tones.wait,
    high: tones.bad,
    critical: tones.bad,
};

export function EcosystemBadge({ ecosystem }: { ecosystem: Ecosystem }) {
    return (
        <Badge variant="secondary" className="font-mono text-[11px] font-normal">
            {ecosystem === 'composer' ? 'Composer' : 'npm'}
        </Badge>
    );
}

/** What the rules say about one version. */
export function VerdictBadge({ status, label }: { status: VerdictStatus; label?: string }) {
    const { icon: Icon, tone } = verdicts[status];

    return (
        <Badge variant="outline" className={cn('gap-1.5 font-medium whitespace-nowrap', tone)}>
            <Icon aria-hidden="true" className="size-3.5" />
            {label ?? verdicts[status].label}
        </Badge>
    );
}

export function SeverityBadge({ severity, label }: { severity: Severity; label?: string }) {
    return (
        <Badge variant="outline" className={cn('font-medium whitespace-nowrap', severities[severity])}>
            {label ?? severity[0].toUpperCase() + severity.slice(1)}
        </Badge>
    );
}

/** Where a package stands as a whole, in one badge. */
export function PackageState({ pkg }: { pkg: PackageSummary }) {
    if (pkg.status === 'blocked') {
        return <VerdictBadge status="blocked" label="Blocked" />;
    }

    if (pkg.status === 'requested') {
        return <VerdictBadge status="held" label="Waiting for review" />;
    }

    if (pkg.direct) {
        return (
            <Badge variant="outline" className={cn('gap-1.5 font-medium whitespace-nowrap', tones.quiet)}>
                <ArrowUpRight aria-hidden="true" className="size-3.5" />
                Direct
            </Badge>
        );
    }

    if (pkg.flagged_count > 0) {
        return (
            <Badge variant="outline" className={cn('gap-1.5 font-medium whitespace-nowrap', tones.bad)}>
                <ShieldAlert aria-hidden="true" className="size-3.5" />
                {pkg.flagged_count} flagged
            </Badge>
        );
    }

    return <VerdictBadge status="allowed" label={pkg.kind === 'private' ? 'Private' : 'Mirrored'} />;
}

/** What a waiting time means for somebody who waits for a release. */
export const cooldownLabel = (days: number): string => (days === 0 ? 'No waiting' : plural(days, 'day', 'days'));

export const severityOrder: Severity[] = ['critical', 'high', 'medium', 'low'];
