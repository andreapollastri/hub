import { Pager } from '@/components/audit-events';
import InputError from '@/components/input-error';
import { SeverityBadge } from '@/components/packages';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { timeAgo } from '@/lib/hub';
import { cn } from '@/lib/utils';
import { type FindingFilters, type FindingInfo, type FindingsPage, type Option, type Severity } from '@/types/hub';
import { Link, router, useForm } from '@inertiajs/react';
import { type FormEventHandler, useState } from 'react';

/** The same words as App\Enums\DismissReason. */
const DISMISS_REASONS: Option[] = [
    { value: 'revoked', label: 'Revoked: it opens nothing any more' },
    { value: 'false', label: 'Not a problem' },
    { value: 'accepted', label: 'A risk we take' },
];

const STATES: { value: FindingFilters['state']; label: string }[] = [
    { value: 'open', label: 'Open' },
    { value: 'dismissed', label: 'Dismissed' },
    { value: 'fixed', label: 'Fixed' },
];

/** The open ones, by how bad they are. */
export function SeverityCounts({ severities }: { severities: Record<Severity, number> }) {
    return (
        <dl className="grid grid-cols-2 gap-4 lg:grid-cols-4">
            {(['critical', 'high', 'medium', 'low'] as const).map((severity) => (
                <div key={severity} className="rounded-xl border p-4">
                    <dt className="text-muted-foreground text-sm">{severity[0].toUpperCase() + severity.slice(1)}</dt>
                    <dd
                        className={cn(
                            'text-2xl font-semibold tabular-nums',
                            severities[severity] === 0
                                ? 'text-muted-foreground'
                                : ['critical', 'high'].includes(severity)
                                  ? 'text-red-600 dark:text-red-400'
                                  : severity === 'medium' && 'text-amber-600 dark:text-amber-400',
                        )}
                    >
                        {severities[severity]}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

/** The findings, with the choice of which ones. */
export function Findings({
    findings,
    filters,
    kinds,
    previous,
    next,
    url,
    query = {},
    nothing,
}: FindingsPage & { url: string; query?: Record<string, string>; nothing: string }) {
    const to = (changes: Partial<FindingFilters>) => {
        const chosen = { ...query, ...filters, ...changes };
        const params = new URLSearchParams(
            Object.entries(chosen).filter(([key, value]) => value && !(key === 'state' && value === 'open')) as string[][],
        );

        return params.size > 0 ? `${url}?${params}` : url;
    };
    const pill = (label: string, href: string, on: boolean, count?: number) => (
        <Link
            key={label}
            href={href}
            preserveScroll
            aria-current={on ? 'true' : undefined}
            className={cn(
                'rounded-md px-2.5 py-1 text-sm whitespace-nowrap',
                on ? 'bg-muted font-medium' : 'text-muted-foreground hover:text-foreground',
            )}
        >
            {label}
            {!!count && <span className="text-muted-foreground ml-1.5 text-xs tabular-nums">{count}</span>}
        </Link>
    );

    return (
        <div className="grid grid-cols-1 gap-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <nav aria-label="State" className="flex gap-1">
                    {STATES.map((state) => pill(state.label, to({ state: state.value }), filters.state === state.value))}
                </nav>
                <nav aria-label="Kind" className="flex flex-wrap gap-1">
                    {pill('All', to({ kind: null }), filters.kind === null)}
                    {kinds.map((kind) => pill(kind.label, to({ kind: kind.value }), filters.kind === kind.value, kind.count))}
                </nav>
            </div>
            {findings.length === 0 ? (
                <p className="text-muted-foreground rounded-xl border border-dashed px-6 py-10 text-center text-sm">{nothing}</p>
            ) : (
                <ul className="divide-y rounded-xl border">
                    {findings.map((finding) => (
                        <Finding key={finding.repository + finding.fingerprint} finding={finding} withRepository={'project' in query} />
                    ))}
                </ul>
            )}
            <Pager previous={previous} next={next} />
        </div>
    );
}

/** One problem: what it is, where, and what somebody decided about it. */
export function Finding({ finding, withRepository = false, commit }: { finding: FindingInfo; withRepository?: boolean; commit?: string }) {
    const { details } = finding;
    const base = `/projects/${finding.repository}`;
    const url = `${base}/security/findings/${finding.fingerprint}`;
    const place = `${finding.path}${finding.line === null ? '' : `:${finding.line}`}`;

    return (
        <li className="flex flex-wrap items-start gap-x-4 gap-y-3 p-4">
            <div className="grid min-w-0 flex-1 basis-72 gap-1.5">
                <div className="flex flex-wrap items-center gap-2">
                    <SeverityBadge severity={finding.severity} />
                    <p className="text-sm font-medium break-words">{finding.title}</p>
                </div>
                {details?.package && (
                    <p className="text-sm">
                        <span className="font-mono text-[13px]">
                            {details.package} {details.version}
                        </span>
                        <span className="text-muted-foreground">
                            {details.fixed ? `, fixed in ${details.fixed}` : ', no fixed version yet'}
                            {details.dev && ', only for development'}
                        </span>
                    </p>
                )}
                {finding.excerpt && <pre className="bg-muted/60 overflow-x-auto rounded-md px-3 py-2 font-mono text-xs">{finding.excerpt}</pre>}
                <p className="text-muted-foreground flex flex-wrap gap-x-2 text-xs">
                    {withRepository && (
                        <Link href={`${base}/security`} className="text-foreground underline-offset-4 hover:underline">
                            {finding.repository}
                        </Link>
                    )}
                    {finding.gone_at !== null || finding.state === 'fixed' ? (
                        <span className="font-mono break-all">{place}</span>
                    ) : (
                        <Link
                            href={`${base}/blob/${commit ?? finding.branch}/${finding.path}${finding.line === null ? '' : `#L${finding.line}`}`}
                            className="text-foreground font-mono break-all underline-offset-4 hover:underline"
                        >
                            {place}
                        </Link>
                    )}
                    {details?.link && (
                        <a href={details.link} rel="noreferrer noopener" className="underline underline-offset-4">
                            {details.cve ?? finding.rule}
                        </a>
                    )}
                    {finding.seen_at !== null && <span>found {timeAgo(finding.seen_at)}</span>}
                    {finding.fixed_at !== null && <span>fixed {timeAgo(finding.fixed_at)}</span>}
                </p>
                {finding.gone_at !== null && finding.state === 'open' && (
                    <p className="text-xs text-amber-700 dark:text-amber-400">
                        It is no longer in the files, and still in the history: whoever has a clone has it. Revoke it where it was made, then say so
                        here.
                    </p>
                )}
                {finding.state === 'dismissed' && (
                    <p className="text-muted-foreground text-xs">
                        {finding.reason_label}
                        {finding.note && `: “${finding.note}”`}
                        {finding.decided_by && ` · ${finding.decided_by}`}
                        {finding.decided_at !== null && `, ${timeAgo(finding.decided_at)}`}
                    </p>
                )}
            </div>
            {finding.can_decide && finding.state === 'open' && <Dismiss finding={finding} url={url} />}
            {finding.can_decide && finding.state === 'dismissed' && (
                <Button variant="outline" size="sm" onClick={() => router.delete(url, { preserveScroll: true })}>
                    Open again
                </Button>
            )}
        </li>
    );
}

function Dismiss({ finding, url }: { finding: FindingInfo; url: string }) {
    const [open, setOpen] = useState(false);
    const secret = finding.kind === 'secret';
    // Only a key can be revoked
    const choices = DISMISS_REASONS.filter((reason) => secret || reason.value !== 'revoked');
    const form = useForm({ reason: choices[0].value, note: '' });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.put(url, { preserveScroll: true, onSuccess: () => setOpen(false) });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    Dismiss
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Dismiss it</DialogTitle>
                        <DialogDescription>
                            It stops nothing any more, in this repository. Who did it and why is written here and in the security log.
                        </DialogDescription>
                    </DialogHeader>
                    <fieldset className="grid gap-2">
                        <legend className="sr-only">Why</legend>
                        {choices.map((reason) => (
                            <label
                                key={reason.value}
                                className="has-checked:border-foreground flex cursor-pointer gap-3 rounded-md border p-3 text-sm"
                            >
                                <input
                                    type="radio"
                                    name="reason"
                                    checked={form.data.reason === reason.value}
                                    onChange={() => form.setData('reason', reason.value)}
                                    className="accent-foreground"
                                />
                                {reason.label}
                            </label>
                        ))}
                        <InputError message={form.errors.reason} />
                    </fieldset>
                    <div className="grid gap-2">
                        <Label htmlFor="note">For whoever reads it later</Label>
                        <Input id="note" value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} maxLength={1000} />
                        <InputError message={form.errors.note} />
                    </div>
                    <DialogFooter>
                        <Button disabled={form.processing}>Dismiss</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
