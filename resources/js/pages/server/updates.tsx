import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import AppLayout from '@/layouts/app-layout';
import { timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type Build, type UpdatesInfo } from '@/types/hub';
import { Head, router, usePage } from '@inertiajs/react';
import { ArrowUpCircle, LoaderCircle, RefreshCw } from 'lucide-react';
import { useEffect, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Updates', href: urls.updates() }];

const outcomes = {
    ok: { label: 'Installed', variant: 'secondary' },
    'up-to-date': { label: 'Up to date', variant: 'secondary' },
    failed: { label: 'Failed', variant: 'destructive' },
} as const;

export default function Updates({ updates }: { updates: UpdatesInfo }) {
    const { errors } = usePage().props;
    const [asking, setAsking] = useState<string | null>(null);
    const busy = updates.running || asking !== null;

    const send = (what: string, method: 'post' | 'put', url: string, data: Record<string, string | boolean> = {}) =>
        router.visit(url, {
            method,
            data,
            preserveScroll: true,
            onStart: () => setAsking(what),
            onFinish: () => setAsking(null),
        });

    const update = () => {
        if (
            window.confirm(
                `Update Hub to ${updates.available}? It makes a backup first, and puts everything back if a step fails. Hub is away for a few seconds, at the end.`,
            )
        ) {
            send('update', 'post', urls.updates());
        }
    };

    const force = () => {
        if (
            window.confirm(
                'Force an update? Hub is built and installed again even when it is on the newest build already, with the same backup as every update. It never goes back to an older build.',
            )
        ) {
            send('force', 'post', urls.updates(), { force: true });
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Updates" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Updates</h1>
                        <p className="text-muted-foreground max-w-3xl text-sm">
                            The version of Hub on this server, the builds it follows and its update of every night.
                        </p>
                    </div>
                    {updates.managed && (
                        <div className="flex flex-wrap gap-2">
                            <Button variant="outline" size="sm" disabled={busy} onClick={() => send('check', 'post', `${urls.updates()}/check`)}>
                                <RefreshCw className={asking === 'check' ? 'animate-spin' : ''} aria-hidden />
                                {asking === 'check' ? 'Checking…' : 'Check now'}
                            </Button>
                            <Button variant="outline" size="sm" disabled={busy} onClick={force}>
                                Force update
                            </Button>
                            {updates.available && (
                                <Button size="sm" disabled={busy} onClick={update}>
                                    <ArrowUpCircle aria-hidden />
                                    Update to {updates.available}
                                </Button>
                            )}
                        </div>
                    )}
                </div>

                {errors.updates && (
                    <Alert variant="destructive">
                        <AlertTitle>That did not work</AlertTitle>
                        <AlertDescription>{errors.updates}</AlertDescription>
                    </Alert>
                )}

                {updates.running && <Progress message={updates.message} />}

                {updates.managed ? (
                    <Managed updates={updates} busy={busy} send={send} />
                ) : (
                    <Alert>
                        <AlertTitle>Hub does not update itself here</AlertTitle>
                        <AlertDescription>
                            Updates belong to the servers set up by the installer. This copy was set up by hand: update it with Git, as you would any
                            Laravel application.
                        </AlertDescription>
                    </Alert>
                )}
            </div>
        </AppLayout>
    );
}

interface ManagedProps {
    updates: UpdatesInfo;
    busy: boolean;
    send: (what: string, method: 'post' | 'put', url: string, data?: Record<string, string | boolean>) => void;
}

function Managed({ updates, busy, send }: ManagedProps) {
    const last = updates.last;

    return (
        <>
            <div className="grid gap-4 lg:grid-cols-3">
                <Card>
                    <CardHeader>
                        <CardDescription>Installed</CardDescription>
                        <CardTitle className="text-xl">{updates.version ?? updates.installed?.name}</CardTitle>
                    </CardHeader>
                    <CardContent className="text-muted-foreground text-sm">
                        Build <BuildLink build={updates.installed} />
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardDescription>{updates.channel === 'beta' ? 'Newest on the main branch' : 'Newest release'}</CardDescription>
                        <CardTitle className="flex flex-wrap items-center gap-2 text-xl">
                            {updates.newest?.name ?? 'None yet'}
                            {updates.available ? (
                                <Badge>Update available</Badge>
                            ) : (
                                updates.checked_at && !updates.waiting && <Badge variant="secondary">Up to date</Badge>
                            )}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="text-muted-foreground grid gap-2 text-sm">
                        <p>{updates.checked_at ? `Checked ${timeAgo(updates.checked_at)}` : 'Never checked'}</p>
                        {updates.waiting && <p className="text-foreground">{updates.waiting}</p>}
                        {updates.changelog && (
                            <p>
                                <a href={updates.changelog} target="_blank" rel="noreferrer" className="text-foreground underline underline-offset-4">
                                    What changed
                                </a>
                            </p>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardDescription>Automatic updates</CardDescription>
                        <CardTitle className="text-xl">{updates.automatic ? `Every night at ${updates.nightly}` : 'Off'}</CardTitle>
                    </CardHeader>
                    <CardContent className="text-muted-foreground grid justify-items-start gap-3 text-sm">
                        <p>
                            {updates.automatic
                                ? 'The newest build of the channel is installed when there is one. The time is the one of the server.'
                                : 'Hub still looks for updates every night, and installs them only when you ask.'}
                        </p>
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={busy}
                            onClick={() => send('automatic', 'put', `${urls.updates()}/automatic`, { automatic: !updates.automatic })}
                        >
                            Turn {updates.automatic ? 'off' : 'on'}
                        </Button>
                    </CardContent>
                </Card>
            </div>

            <Card>
                <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-4 space-y-0">
                    <div className="grid max-w-2xl gap-1.5">
                        <CardTitle className="text-base">Channel</CardTitle>
                        <CardDescription>
                            {updates.channel === 'beta'
                                ? 'Beta: Hub follows the main branch and installs every new commit, before it becomes a release.'
                                : 'Stable: Hub installs the releases, and nothing in between.'}
                        </CardDescription>
                    </div>
                    <ToggleGroup
                        type="single"
                        variant="outline"
                        size="sm"
                        value={updates.channel}
                        disabled={busy}
                        aria-label="Channel"
                        onValueChange={(channel) => {
                            if (channel && channel !== updates.channel) {
                                send('channel', 'put', `${urls.updates()}/channel`, { channel });
                            }
                        }}
                    >
                        <ToggleGroupItem value="stable">Stable</ToggleGroupItem>
                        <ToggleGroupItem value="beta">Beta</ToggleGroupItem>
                    </ToggleGroup>
                </CardHeader>
                <CardContent className="text-muted-foreground text-sm">
                    Hub never goes backwards. Back on stable after beta, it keeps the build it has until a release contains it.
                </CardContent>
            </Card>

            {last && (
                <Card>
                    <CardHeader>
                        <CardTitle className="flex flex-wrap items-center gap-2 text-base">
                            Last update
                            <Badge variant={outcomes[last.status]?.variant ?? 'secondary'}>{outcomes[last.status]?.label ?? last.status}</Badge>
                        </CardTitle>
                        <CardDescription>
                            {timeAgo(last.finished_at)}
                            {last.automatic ? ', by itself' : ''}
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-3 text-sm">
                        {last.message && <p>{last.message}</p>}
                        {last.log.length > 0 && (
                            <Collapsible defaultOpen={last.status === 'failed'} className="grid justify-items-start gap-3">
                                <CollapsibleTrigger asChild>
                                    <Button variant="outline" size="sm">
                                        Log
                                    </Button>
                                </CollapsibleTrigger>
                                <CollapsibleContent className="w-full min-w-0">
                                    <pre className="bg-muted max-h-96 overflow-auto rounded-md p-3 font-mono text-xs leading-relaxed">
                                        {last.log.join('\n')}
                                    </pre>
                                </CollapsibleContent>
                            </Collapsible>
                        )}
                    </CardContent>
                </Card>
            )}
        </>
    );
}

function BuildLink({ build }: { build: Build | null }) {
    if (!build?.url) {
        return <span className="font-mono text-[13px]">{build?.name ?? 'unknown'}</span>;
    }

    return (
        <a href={build.url} target="_blank" rel="noreferrer" className="text-foreground font-mono text-[13px] underline underline-offset-4">
            {build.name}
        </a>
    );
}

/** Follows an update that is going, and opens the page again on the new version when it is done. */
function Progress({ message }: { message: string | null }) {
    const [text, setText] = useState(message);

    useEffect(() => {
        const timer = setInterval(async () => {
            try {
                const response = await fetch(`${urls.updates()}/status`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

                if (!response.ok) {
                    setText('Hub is switching to the new version');

                    return;
                }

                const status = (await response.json()) as { running: boolean; message: string | null };

                if (status.running) {
                    setText(status.message);
                } else {
                    // The interface of the new version, too
                    window.location.reload();
                }
            } catch {
                setText('Hub is switching to the new version');
            }
        }, 3000);

        return () => clearInterval(timer);
    }, []);

    return (
        <Alert role="status">
            <LoaderCircle className="size-4 animate-spin" aria-hidden />
            <AlertTitle>{text ?? 'The update is running'}…</AlertTitle>
            <AlertDescription>It takes a few minutes. This page opens again by itself when it is done; you can leave it.</AlertDescription>
        </Alert>
    );
}
