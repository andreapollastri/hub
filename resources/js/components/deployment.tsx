import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { formatDuration, plural, timeAgo, urls } from '@/lib/hub';
import { cn } from '@/lib/utils';
import { type DeploymentStatus, type DeploymentStep, type DeploymentSummary, type EnvironmentInfo } from '@/types/hub';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowUpRight, Ban, Check, Clock, Hand, LoaderCircle, Minus, MoreHorizontal, Pause, ShieldX, Undo2, X, type LucideIcon } from 'lucide-react';
import { useState, type FormEventHandler } from 'react';

const good = 'text-emerald-600 dark:text-emerald-400';
const bad = 'text-red-600 dark:text-red-400';
const busy = 'text-blue-600 dark:text-blue-400';
const late = 'text-amber-600 dark:text-amber-400';

const looks: Record<DeploymentStatus, { icon: LucideIcon; tone: string; spin?: boolean }> = {
    checking: { icon: LoaderCircle, tone: busy, spin: true },
    waiting: { icon: Hand, tone: late },
    queued: { icon: Clock, tone: 'text-muted-foreground' },
    running: { icon: LoaderCircle, tone: busy, spin: true },
    succeeded: { icon: Check, tone: good },
    failed: { icon: X, tone: bad },
    rolled_back: { icon: Undo2, tone: bad },
    blocked: { icon: ShieldX, tone: bad },
    rejected: { icon: Ban, tone: 'text-muted-foreground' },
    canceled: { icon: Ban, tone: 'text-muted-foreground' },
    superseded: { icon: Minus, tone: 'text-muted-foreground' },
};

export function DeploymentBadge({ deployment, label }: { deployment: Pick<DeploymentSummary, 'status' | 'label'>; label?: string }) {
    const { icon: Icon, tone, spin } = looks[deployment.status];

    return (
        <Badge variant="outline" className={cn('gap-1.5 font-medium whitespace-nowrap', tone)}>
            <Icon aria-hidden className={cn('size-3.5', spin && 'animate-spin')} />
            {label ?? deployment.label}
        </Badge>
    );
}

const steps: Record<DeploymentStep['state'], { icon: LucideIcon; tone: string; label: string }> = {
    running: { icon: LoaderCircle, tone: cn(busy, 'animate-spin'), label: 'Going on' },
    done: { icon: Check, tone: good, label: 'Done' },
    failed: { icon: X, tone: bad, label: 'Failed' },
    skipped: { icon: Minus, tone: 'text-muted-foreground', label: 'Skipped' },
};

export function StepIcon({ step, waits }: { step: DeploymentStep; waits?: boolean }) {
    const { icon: Icon, tone, label } = waits ? { icon: Hand, tone: late, label: 'Waiting' } : steps[step.state];

    return <Icon role="img" aria-label={label} className={cn('mt-0.5 size-4 shrink-0', tone)} />;
}

/** Who made it happen, in one line. */
export function whoDeployed(deployment: DeploymentSummary): string {
    const by = deployment.by === null ? '' : ` by ${deployment.by}`;

    if (deployment.kind === 'rollback') {
        return `Rollback${by}`;
    }

    if (!deployment.automatic) {
        return `By hand${by}`;
    }

    return deployment.pipeline === null ? `Pushed${by}` : `Pipeline #${deployment.pipeline}${by}`;
}

/** Releases, newest first. */
export function DeploymentList({
    deployments,
    base,
    showEnvironment = true,
}: {
    deployments: DeploymentSummary[];
    base: string;
    showEnvironment?: boolean;
}) {
    return (
        <ul className="divide-y">
            {deployments.map((deployment) => (
                <li key={deployment.number} className="flex flex-wrap items-center gap-x-4 gap-y-1.5 py-3 first:pt-0 last:pb-0">
                    <div className="min-w-0 flex-1 basis-64">
                        <Link
                            href={`${base}/deployments/${deployment.number}`}
                            className="block truncate text-sm font-medium underline-offset-4 hover:underline"
                        >
                            <span className="text-muted-foreground font-normal">#{deployment.number}</span>{' '}
                            {deployment.commit.subject || deployment.commit.short}
                        </Link>
                        <p className="text-muted-foreground text-xs">
                            {showEnvironment && <span className="text-foreground">{deployment.environment}</span>}
                            {showEnvironment && ' · '}
                            {deployment.pull && `#${deployment.pull.number} ${deployment.pull.title} · `}
                            {whoDeployed(deployment)} · {timeAgo(deployment.created_at)}
                            {deployment.duration !== null && ` · ${formatDuration(deployment.duration)}`}
                        </p>
                    </div>
                    <span className="text-muted-foreground font-mono text-[13px]">{deployment.commit.short}</span>
                    <DeploymentBadge
                        deployment={deployment}
                        label={
                            deployment.status === 'succeeded' ? (deployment.release === null ? 'Done' : `Release ${deployment.release}`) : undefined
                        }
                    />
                </li>
            ))}
        </ul>
    );
}

/** The ones that wait for a yes, with the two answers. */
export function Decision({ deployment, base, canDecide }: { deployment: DeploymentSummary; base: string; canDecide: boolean }) {
    const [rejecting, setRejecting] = useState(false);
    const [sending, setSending] = useState(false);
    const { errors } = usePage().props;
    const url = `${base}/deployments/${deployment.number}`;
    const form = useForm({ note: '' });

    const reject: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(`${url}/reject`, { preserveScroll: true, onSuccess: () => setRejecting(false) });
    };

    if (!canDecide) {
        return <p className="text-muted-foreground text-sm">An owner or a maintainer has to say yes.</p>;
    }

    return (
        <div className="grid gap-2">
            <div className="flex flex-wrap gap-2">
                <Button
                    size="sm"
                    disabled={sending}
                    onClick={() =>
                        router.post(
                            `${url}/approve`,
                            {},
                            { preserveScroll: true, onStart: () => setSending(true), onFinish: () => setSending(false) },
                        )
                    }
                >
                    <Check aria-hidden />
                    Approve
                </Button>
                <Button size="sm" variant="outline" onClick={() => setRejecting(true)}>
                    Reject
                </Button>
            </div>
            <InputError message={errors.deployment} />
            <Dialog open={rejecting} onOpenChange={setRejecting}>
                <DialogContent>
                    <form onSubmit={reject} className="grid gap-4">
                        <DialogHeader>
                            <DialogTitle>
                                Reject {deployment.commit.short} for {deployment.environment}?
                            </DialogTitle>
                            <DialogDescription>It does not go out. Another commit, or this one deployed again, asks again.</DialogDescription>
                        </DialogHeader>
                        <div className="grid gap-2">
                            <Label htmlFor="note">Why (optional)</Label>
                            <Input id="note" value={form.data.note} onChange={(event) => form.setData('note', event.target.value)} maxLength={500} />
                            <InputError message={form.errors.note} />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setRejecting(false)}>
                                Cancel
                            </Button>
                            <Button disabled={form.processing}>Reject</Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    );
}

function Fact({ name, children }: { name: string; children: React.ReactNode }) {
    return (
        <div className="grid grid-cols-[6.5rem_minmax(0,1fr)] gap-2">
            <dt className="text-muted-foreground">{name}</dt>
            <dd className="min-w-0 break-words">{children}</dd>
        </div>
    );
}

/** One environment: what is live, what is on its way, and what can be done. */
export function EnvironmentCard({
    environment,
    base,
    can,
    settings = false,
}: {
    environment: EnvironmentInfo;
    base: string;
    can: { write: boolean; manage: boolean };
    /** With the choices of the owners and the maintainers, which belong to the page of the repository. */
    settings?: boolean;
}) {
    const [asking, setAsking] = useState<'rollback' | 'pause' | 'application' | null>(null);
    const url = `${base}/deployments/environments/${environment.name}`;
    const { live, latest } = environment;
    const site = environment.domain === null ? null : `https://${environment.domain}`;
    // The last one is what is live, unless something came after it
    const news = latest !== null && latest.number !== live?.number ? latest : null;

    return (
        <Card className="min-w-0">
            <CardHeader className="gap-1.5">
                <div className="flex flex-wrap items-center gap-2">
                    <CardTitle className="text-lg">{environment.name}</CardTitle>
                    {environment.paused && (
                        <Badge variant="outline" className={cn('gap-1.5', late)}>
                            <Pause aria-hidden className="size-3.5" />
                            Paused
                        </Badge>
                    )}
                    {environment.gone && <Badge variant="outline">Not in the file any more</Badge>}
                    {settings && can.write && !environment.gone && (
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button variant="ghost" size="icon" className="-my-2 ml-auto" aria-label={`More for ${environment.name}`}>
                                    <MoreHorizontal />
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end">
                                <DropdownMenuItem onSelect={() => router.post(`${url}/check`, {}, { preserveScroll: true })}>
                                    Ask the server again
                                </DropdownMenuItem>
                                {can.manage && (
                                    <DropdownMenuItem
                                        onSelect={() =>
                                            environment.paused ? router.put(url, { paused: false }, { preserveScroll: true }) : setAsking('pause')
                                        }
                                    >
                                        {environment.paused ? 'Let releases go again' : 'Pause'}
                                    </DropdownMenuItem>
                                )}
                                {can.manage && !environment.pulls && !environment.file_asks && (
                                    <DropdownMenuItem
                                        onSelect={() => router.put(url, { always_ask: !environment.always_ask }, { preserveScroll: true })}
                                    >
                                        {environment.always_ask ? 'Do not ask for an approval' : 'Always ask for an approval'}
                                    </DropdownMenuItem>
                                )}
                            </DropdownMenuContent>
                        </DropdownMenu>
                    )}
                </div>
                {site !== null && !environment.pulls && (
                    <CardDescription>
                        <a href={site} className="inline-flex items-center gap-1 underline-offset-4 hover:underline" rel="noreferrer">
                            {environment.domain}
                            <ArrowUpRight aria-hidden className="size-3.5" />
                        </a>
                    </CardDescription>
                )}
            </CardHeader>
            <CardContent className="grid grid-cols-1 gap-4 text-sm">
                {environment.paused && (
                    <p className="text-muted-foreground">
                        Nothing goes out{environment.paused.why && `: ${environment.paused.why}`}.{' '}
                        {environment.paused.by && `${environment.paused.by}, ${timeAgo(environment.paused.at)}.`}
                    </p>
                )}
                {environment.creating ? (
                    <p className="flex items-center gap-2">
                        <LoaderCircle aria-hidden className={cn('size-4 animate-spin', busy)} />
                        The server is creating {environment.app}. It takes a few minutes.
                    </p>
                ) : (
                    environment.error && (
                        <div className="grid justify-items-start gap-2">
                            <p className={bad}>{environment.error}</p>
                            {environment.missing && can.manage && settings && (
                                <Button size="sm" variant="outline" onClick={() => setAsking('application')}>
                                    Create it
                                </Button>
                            )}
                        </div>
                    )
                )}

                {!environment.pulls && (
                    <dl className="grid gap-1.5">
                        <Fact name="Live">
                            {live === null ? (
                                <span className="text-muted-foreground">Nothing yet</span>
                            ) : live.commit === null ? (
                                `Release ${live.release}`
                            ) : (
                                <>
                                    <Link
                                        href={`${base}/commit/${live.commit.sha}`}
                                        className="font-mono text-[13px] underline-offset-4 hover:underline"
                                    >
                                        {live.commit.short}
                                    </Link>{' '}
                                    {live.commit.subject}
                                </>
                            )}
                        </Fact>
                        {live !== null && (
                            <Fact name="Since">
                                {timeAgo(live.at)}
                                {live.number === null ? ', done on the server and not by Hub' : live.by && `, by ${live.by}`}
                            </Fact>
                        )}
                        {live !== null && live.behind !== null && (
                            <Fact name="Behind">
                                {live.behind === 0 ? 'Nothing' : `${environment.default_branch} by ${plural(live.behind, 'commit', 'commits')}`}
                            </Fact>
                        )}
                        <Fact name="Comes from">
                            {environment.comes_from}
                            {environment.approval && ', after an approval'}
                        </Fact>
                        <Fact name="Server">
                            {environment.server}, {environment.app}
                            {environment.php && `, PHP ${environment.php}`}
                        </Fact>
                    </dl>
                )}

                {environment.pulls && (
                    <div className="grid gap-3">
                        <p className="text-muted-foreground">
                            Every open pull request has an application of its own on {environment.server}, like {environment.app}, until it closes.
                        </p>
                        {environment.previews.length === 0 ? (
                            <p>None now.</p>
                        ) : (
                            <ul className="divide-y">
                                {environment.previews.map((preview) => (
                                    <li key={preview.number} className="grid gap-0.5 py-2 first:pt-0 last:pb-0">
                                        <Link
                                            href={`${base}/pulls/${preview.number}`}
                                            className="truncate font-medium underline-offset-4 hover:underline"
                                        >
                                            #{preview.number} {preview.title}
                                        </Link>
                                        {preview.url && !preview.closing && (
                                            <a
                                                href={preview.url}
                                                className="text-muted-foreground truncate text-xs underline-offset-4 hover:underline"
                                                rel="noreferrer"
                                            >
                                                {preview.url.replace('https://', '')}
                                            </a>
                                        )}
                                        {preview.closing && (
                                            <span className={cn('text-xs', preview.error ? bad : 'text-muted-foreground')}>
                                                {preview.error ? `Still on the server: ${preview.error}` : 'Being removed'}
                                            </span>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                )}

                {news !== null && (
                    <div className="grid gap-2 rounded-lg border p-3">
                        <div className="flex flex-wrap items-center gap-2">
                            <DeploymentBadge deployment={news} />
                            <Link
                                href={`${base}/deployments/${news.number}`}
                                className="min-w-0 flex-1 truncate font-medium underline-offset-4 hover:underline"
                            >
                                {news.commit.subject || news.commit.short}
                            </Link>
                        </div>
                        {news.error && <p className="text-muted-foreground text-xs">{news.error}</p>}
                        {news.status === 'waiting' && settings && <Decision deployment={news} base={base} canDecide={can.manage} />}
                    </div>
                )}

                {environment.back_to !== null && settings && (latest === null || latest.over || latest.status === 'waiting') && (
                    <div>
                        <Button size="sm" variant="outline" onClick={() => setAsking('rollback')}>
                            <Undo2 aria-hidden />
                            Roll back
                        </Button>
                    </div>
                )}
            </CardContent>

            <Dialog open={asking !== null} onOpenChange={(open) => !open && setAsking(null)}>
                {asking === 'rollback' && environment.back_to && (
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>Roll {environment.name} back?</DialogTitle>
                            <DialogDescription>
                                Release {environment.back_to.release} ({environment.back_to.short}, {environment.back_to.subject}) gets the traffic
                                again in a few seconds. The database stays as it is: what its migrations changed is not undone.
                            </DialogDescription>
                        </DialogHeader>
                        <DialogFooter>
                            <Button variant="outline" onClick={() => setAsking(null)}>
                                Cancel
                            </Button>
                            <Button onClick={() => router.post(`${url}/rollback`)}>Roll back</Button>
                        </DialogFooter>
                    </DialogContent>
                )}
                {asking === 'pause' && <PauseForm name={environment.name} url={url} onDone={() => setAsking(null)} />}
                {asking === 'application' && <ApplicationForm environment={environment} url={url} onDone={() => setAsking(null)} />}
            </Dialog>
        </Card>
    );
}

function PauseForm({ name, url, onDone }: { name: string; url: string; onDone: () => void }) {
    const form = useForm({ paused: true, why: '' });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.put(url, { preserveScroll: true, onSuccess: onDone });
    };

    return (
        <DialogContent>
            <form onSubmit={submit} className="grid gap-4">
                <DialogHeader>
                    <DialogTitle>Pause {name}?</DialogTitle>
                    <DialogDescription>
                        Releases wait until somebody lets them go again, and then only the last one goes. Going back is always possible.
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-2">
                    <Label htmlFor="why">Why (optional)</Label>
                    <Input
                        id="why"
                        value={form.data.why}
                        onChange={(event) => form.setData('why', event.target.value)}
                        placeholder="The sales start tomorrow"
                        maxLength={200}
                    />
                    <InputError message={form.errors.why} />
                </div>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onDone}>
                        Cancel
                    </Button>
                    <Button disabled={form.processing}>Pause</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    );
}

// Radix has no empty value for an item
const DEFAULT = 'default';

function ApplicationForm({ environment, url, onDone }: { environment: EnvironmentInfo; url: string; onDone: () => void }) {
    const form = useForm({ domain: '', php: '', database: DEFAULT });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, php: data.php || null, database: data.database === DEFAULT ? null : data.database }));
        form.post(`${url}/application`, { preserveScroll: true, onSuccess: onDone });
    };

    return (
        <DialogContent>
            <form onSubmit={submit} className="grid gap-4">
                <DialogHeader>
                    <DialogTitle>
                        Create {environment.app} on {environment.server}
                    </DialogTitle>
                    <DialogDescription>
                        A Laravel application with its database, its user and its queue. Cipi makes them and keeps the passwords: Hub neither sees nor
                        stores them.
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-2">
                    <Label htmlFor="domain">Domain</Label>
                    <Input
                        id="domain"
                        value={form.data.domain}
                        onChange={(event) => form.setData('domain', event.target.value)}
                        placeholder="shop.example.com"
                        required
                    />
                    <InputError message={form.errors.domain} />
                </div>
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid content-start gap-2">
                        <Label htmlFor="php">PHP (optional)</Label>
                        <Input id="php" value={form.data.php} onChange={(event) => form.setData('php', event.target.value)} placeholder="8.6" />
                        <InputError message={form.errors.php} />
                    </div>
                    <div className="grid content-start gap-2">
                        <Label htmlFor="database">Database</Label>
                        <Select value={form.data.database} onValueChange={(database) => form.setData('database', database)}>
                            <SelectTrigger id="database">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={DEFAULT}>The one of the server</SelectItem>
                                <SelectItem value="mariadb">MariaDB</SelectItem>
                                <SelectItem value="mysql">MySQL</SelectItem>
                                <SelectItem value="pgsql">PostgreSQL</SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.database} />
                    </div>
                </div>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onDone}>
                        Cancel
                    </Button>
                    <Button disabled={form.processing}>Create</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    );
}

/** The releases of one commit, for the page of its pipeline and of its pull request. */
export function DeploymentsOf({ deployments, project, repository }: { deployments: DeploymentSummary[]; project: string; repository: string }) {
    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">Deployments of this commit</CardTitle>
            </CardHeader>
            <CardContent>
                <DeploymentList deployments={deployments} base={urls.repository(project, repository)} />
            </CardContent>
        </Card>
    );
}
