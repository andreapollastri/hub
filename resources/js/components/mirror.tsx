import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatDate, timeAgo } from '@/lib/hub';
import { type MirrorInfo } from '@/types/hub';
import { router, useForm, usePage } from '@inertiajs/react';
import { ArrowUpRight, GitBranch, Tag } from 'lucide-react';
import { useEffect, type FormEventHandler } from 'react';

const STATES: Record<MirrorInfo['state'], { label: string; variant: 'secondary' | 'destructive' | 'outline' }> = {
    new: { label: 'Not sent yet', variant: 'outline' },
    working: { label: 'Sending…', variant: 'outline' },
    fine: { label: 'Up to date', variant: 'secondary' },
    stuck: { label: 'Behind', variant: 'destructive' },
    failed: { label: 'No answer', variant: 'destructive' },
};

/** The copy of a repository on GitHub: how it is, and where it goes. */
export function Mirror({ base, mirror }: { base: string; mirror: MirrorInfo | null }) {
    const working = mirror?.state === 'working';

    useEffect(() => {
        if (!working) {
            return;
        }

        const timer = setInterval(() => router.reload({ only: ['mirror'] }), 2000);

        return () => clearInterval(timer);
    }, [working]);

    return (
        <div className="grid items-start gap-4 lg:grid-cols-3">
            <Card className="lg:col-span-2">
                <CardHeader>
                    <CardTitle className="text-base">GitHub sync</CardTitle>
                    <CardDescription>
                        A copy of this repository on GitHub, or on another Git host, that follows this one at every push. It goes one way: from here
                        to there.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    {mirror === null ? <p className="text-muted-foreground text-sm">No copy yet.</p> : <State base={base} mirror={mirror} />}
                </CardContent>
            </Card>
            <MirrorForm key={mirror?.url ?? 'new'} base={base} mirror={mirror} />
        </div>
    );
}

function State({ base, mirror }: { base: string; mirror: MirrorInfo }) {
    const errors = usePage().props.errors as Record<string, string>;
    const diverged = mirror.stuck.filter((ref) => ref.why === 'diverged');
    const refused = mirror.stuck.filter((ref) => ref.why === 'refused');
    const state = STATES[mirror.state];
    const send = (overwrite: boolean) => router.post(`${base}/mirror/sync`, { overwrite }, { preserveScroll: true });

    const overwrite = () => {
        if (window.confirm(`Overwrite ${diverged.map((ref) => ref.name).join(', ')} on ${mirror.place}? The commits that are only there are lost.`)) {
            send(true);
        }
    };

    const remove = () => {
        if (window.confirm(`Stop updating ${mirror.place}? What is there stays as it is.`)) {
            router.delete(`${base}/mirror`, { preserveScroll: true });
        }
    };

    return (
        <div className="grid gap-4">
            <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                <div className="min-w-0 flex-1 basis-60">
                    <a
                        href={mirror.html_url}
                        target="_blank"
                        rel="noreferrer"
                        className="inline-flex items-center gap-1 font-mono text-[13px] font-medium break-all hover:underline"
                    >
                        {mirror.place}
                        <ArrowUpRight className="text-muted-foreground size-3.5 shrink-0" aria-hidden />
                    </a>
                    <p className="text-muted-foreground text-xs">
                        {mirror.branches === null ? 'Every branch' : mirror.branches.join(', ')}
                        {mirror.tags ? ' and every tag' : ', no tags'} ·{' '}
                        {mirror.synced_at ? `Up to date ${timeAgo(mirror.synced_at)}` : 'Never up to date'} · Added{' '}
                        {mirror.created_at ? formatDate(mirror.created_at) : ''}
                        {mirror.created_by ? ` by ${mirror.created_by}` : ''}
                    </p>
                </div>
                <Badge variant={state.variant}>{state.label}</Badge>
                <Button type="button" variant="outline" size="sm" disabled={mirror.state === 'working'} onClick={() => send(false)}>
                    Send now
                </Button>
                <Button type="button" variant="outline" size="sm" onClick={remove}>
                    Stop
                </Button>
            </div>

            {mirror.error && (
                <Alert variant="destructive">
                    <AlertDescription>
                        {mirror.error}
                        {mirror.retry_at ? ' Hub goes on trying.' : ''}
                    </AlertDescription>
                </Alert>
            )}

            {diverged.length > 0 && (
                <div className="grid gap-3 rounded-md border p-4 text-sm">
                    <p>
                        Somebody pushed commits there that are not here. Hub does not throw them away: bring them here with Git and push, or overwrite
                        them.
                    </p>
                    <Refs refs={diverged} />
                    <div>
                        <Button type="button" variant="outline" size="sm" onClick={overwrite}>
                            Overwrite with what is here
                        </Button>
                        <InputError message={errors.mirror} className="mt-2" />
                    </div>
                </div>
            )}

            {refused.length > 0 && (
                <div className="grid gap-3 rounded-md border p-4 text-sm">
                    <p>The other side refused these. A rule of its own is in the way, or the token may not do it.</p>
                    <Refs refs={refused} />
                </div>
            )}
        </div>
    );
}

function Refs({ refs }: { refs: MirrorInfo['stuck'] }) {
    return (
        <ul className="grid gap-1">
            {refs.map((ref) => {
                const Icon = ref.tag ? Tag : GitBranch;

                return (
                    <li key={`${ref.tag}${ref.name}`} className="flex flex-wrap items-center gap-x-2">
                        <Icon className="text-muted-foreground size-3.5" aria-hidden />
                        <span className="font-mono text-[13px] break-all">{ref.name}</span>
                        {ref.said && <span className="text-muted-foreground text-xs">{ref.said}</span>}
                    </li>
                );
            })}
        </ul>
    );
}

function MirrorForm({ base, mirror }: { base: string; mirror: MirrorInfo | null }) {
    const form = useForm({ url: mirror?.url ?? '', token: '', branches: mirror?.branches?.join(', ') ?? '', tags: mirror?.tags ?? true });
    const branches = Object.entries(form.errors).find(([field]) => field.startsWith('branches'))?.[1];

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.put(`${base}/mirror`, { preserveScroll: true, onSuccess: () => form.setData('token', '') });
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">{mirror ? 'Change the copy' : 'Keep a copy on GitHub'}</CardTitle>
                <CardDescription>
                    {mirror
                        ? 'Another address needs a token of its own. What is at the old one stays there.'
                        : 'Create an empty repository there first. Whoever can open it reads the code, with its whole history.'}
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="grid gap-4">
                    <div className="grid gap-2">
                        <Label htmlFor="mirror-url">Address</Label>
                        <Input
                            id="mirror-url"
                            value={form.data.url}
                            onChange={(e) => form.setData('url', e.target.value)}
                            placeholder="https://github.com/acme/shop-api"
                            className="font-mono text-[13px]"
                            autoComplete="off"
                            required
                        />
                        <InputError message={form.errors.url} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="mirror-token">Token</Label>
                        <Input
                            id="mirror-token"
                            type="password"
                            value={form.data.token}
                            onChange={(e) => form.setData('token', e.target.value)}
                            placeholder={mirror ? 'The one it has' : undefined}
                            className="font-mono text-[13px]"
                            autoComplete="off"
                            required={mirror === null}
                        />
                        <p className="text-muted-foreground text-xs">
                            A fine-grained token of GitHub for that repository alone, with Contents and Workflows set to Read and write. Never shown
                            again.
                        </p>
                        <InputError message={form.errors.token} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="mirror-branches">Branches</Label>
                        <Input
                            id="mirror-branches"
                            value={form.data.branches}
                            onChange={(e) => form.setData('branches', e.target.value)}
                            placeholder="All of them, or: main, release/*"
                            className="font-mono text-[13px]"
                            autoComplete="off"
                        />
                        <InputError message={branches} />
                    </div>
                    <Label className="flex items-center gap-2 font-normal">
                        <Checkbox checked={form.data.tags} onCheckedChange={(checked) => form.setData('tags', checked === true)} />
                        The tags too
                    </Label>
                    <Button disabled={form.processing}>{form.processing ? 'Asking…' : mirror ? 'Save' : 'Start the copy'}</Button>
                </form>
            </CardContent>
        </Card>
    );
}
