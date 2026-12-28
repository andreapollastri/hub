import { CopyButton } from '@/components/copy-button';
import InputError from '@/components/input-error';
import { Mirror } from '@/components/mirror';
import { repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useInView } from '@/hooks/use-in-view';
import AppLayout from '@/layouts/app-layout';
import { formatDate, timeAgo, urls } from '@/lib/hub';
import { type DeployTokenInfo, type MirrorInfo, type RepositoryPageProps, type WebhookEvent, type WebhookInfo } from '@/types/hub';
import { Head, router, useForm } from '@inertiajs/react';
import { KeyRound, Webhook } from 'lucide-react';
import { useState, type FormEventHandler } from 'react';

interface Props extends RepositoryPageProps {
    deploy_tokens: DeployTokenInfo[];
    webhooks: WebhookInfo[];
    new_deploy_token: string | null;
    mirror: MirrorInfo | null;
}

export default function RepositoryIntegrations({ project, repository, can, deploy_tokens, webhooks, new_deploy_token, mirror }: Props) {
    const base = urls.integrations(project.slug, repository.slug);
    const breadcrumbs = [...repositoryBreadcrumbs(project, repository), { title: 'Integrations', href: base }];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Integrations · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Integrations" />

                <Webhooks base={base} webhooks={webhooks} />
                <DeployTokens base={base} tokens={deploy_tokens} created={new_deploy_token} />

                <p className="text-muted-foreground text-sm">
                    A server with Cipi adds its webhook and its deploy token by itself, once it has an access token for “Git and API”:{' '}
                    <a href={urls.docs('webhooks')} className="text-foreground font-medium underline underline-offset-4">
                        how to connect it
                    </a>
                    .
                </p>

                <Mirror base={base} mirror={mirror} />
            </div>
        </AppLayout>
    );
}

const EVENTS: Record<WebhookEvent, string> = { push: 'Pushes', pipeline: 'Pipelines', pull_request: 'Pull requests', deployment: 'Deployments' };

/** A secret nobody has to think of: 32 random bytes, written in hexadecimal. */
const randomSecret = () => Array.from(crypto.getRandomValues(new Uint8Array(32)), (byte) => byte.toString(16).padStart(2, '0')).join('');

function Webhooks({ base, webhooks }: { base: string; webhooks: WebhookInfo[] }) {
    const form = useForm<{ url: string; secret: string; branch: string; events: WebhookEvent[] }>({
        url: '',
        secret: '',
        branch: '',
        events: ['push'],
    });
    const [calling, setCalling] = useState<number | null>(null);

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(`${base}/webhooks`, { preserveScroll: true, onSuccess: () => form.reset() });
    };

    const ping = (webhook: WebhookInfo) => {
        router.post(
            `${base}/webhooks/${webhook.id}/ping`,
            {},
            { preserveScroll: true, onStart: () => setCalling(webhook.id), onFinish: () => setCalling(null) },
        );
    };

    const remove = (webhook: WebhookInfo) => {
        if (window.confirm(`Delete the webhook to ${webhook.url}? Hub stops calling it at the next push.`)) {
            router.delete(`${base}/webhooks/${webhook.id}`, { preserveScroll: true });
        }
    };

    return (
        <div className="grid items-start gap-4 lg:grid-cols-3">
            <Card className="lg:col-span-2">
                <CardHeader>
                    <CardTitle className="text-base">Webhooks</CardTitle>
                    <CardDescription>
                        Addresses Hub calls when a branch or a tag moves: a push, a commit from the web editor, a branch that is deleted.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    {webhooks.length === 0 ? (
                        <p className="text-muted-foreground text-sm">No webhooks yet.</p>
                    ) : (
                        <ul className="divide-y">
                            {webhooks.map((webhook) => (
                                <li key={webhook.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 first:pt-0 last:pb-0">
                                    <Webhook className="text-muted-foreground size-4" aria-hidden />
                                    <div className="min-w-0 flex-1 basis-60">
                                        <p className="font-mono text-[13px] font-medium break-all">{webhook.url}</p>
                                        <p className="text-muted-foreground text-xs">
                                            {webhook.events.map((event) => EVENTS[event]).join(', ')}
                                            {webhook.branch ? ` on ${webhook.branch}` : ''} · Added {formatDate(webhook.created_at)}
                                            {webhook.created_by ? ` by ${webhook.created_by}` : ''} ·{' '}
                                            {webhook.delivered_at ? `Last call ${timeAgo(webhook.delivered_at)}` : 'Never called'}
                                            {webhook.error ? `: ${webhook.error}` : ''}
                                        </p>
                                    </div>
                                    {webhook.delivered !== null && (
                                        <Badge variant={webhook.delivered ? 'secondary' : 'destructive'}>{webhook.status ?? 'No answer'}</Badge>
                                    )}
                                    <Button type="button" variant="outline" size="sm" disabled={calling !== null} onClick={() => ping(webhook)}>
                                        {calling === webhook.id ? 'Calling…' : 'Test'}
                                    </Button>
                                    <Button type="button" variant="outline" size="sm" onClick={() => remove(webhook)}>
                                        Delete
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle className="text-base">Add a webhook</CardTitle>
                    <CardDescription>
                        The address comes from the tool that receives the call. So does the secret, or generate one and give it to the tool.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <form onSubmit={submit} className="grid gap-4">
                        <div className="grid gap-2">
                            <Label htmlFor="webhook-url">Address</Label>
                            <Input
                                id="webhook-url"
                                type="url"
                                value={form.data.url}
                                onChange={(e) => form.setData('url', e.target.value)}
                                placeholder="https://webhooks.example.com/shop"
                                className="font-mono text-[13px]"
                                autoComplete="off"
                                required
                            />
                            <InputError message={form.errors.url} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="webhook-secret">Secret</Label>
                            <Input
                                id="webhook-secret"
                                value={form.data.secret}
                                onChange={(e) => form.setData('secret', e.target.value)}
                                className="font-mono text-[13px]"
                                autoComplete="off"
                                spellCheck={false}
                                minLength={16}
                                required
                            />
                            <div className="flex flex-wrap gap-2">
                                <Button type="button" variant="outline" size="sm" onClick={() => form.setData('secret', randomSecret())}>
                                    Generate
                                </Button>
                                {form.data.secret !== '' && <CopyButton text={form.data.secret} label="Copy secret" />}
                            </div>
                            <p className="text-muted-foreground text-xs">
                                Signs every call, so the receiver knows it comes from Hub. Never shown again.
                            </p>
                            <InputError message={form.errors.secret} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="webhook-branch">Branch</Label>
                            <Input
                                id="webhook-branch"
                                value={form.data.branch}
                                onChange={(e) => form.setData('branch', e.target.value)}
                                placeholder="Every branch and tag"
                                className="font-mono text-[13px]"
                                autoComplete="off"
                            />
                            <InputError message={form.errors.branch} />
                        </div>
                        <fieldset className="grid gap-2">
                            <legend className="mb-2 text-sm leading-none font-medium">What it hears of</legend>
                            {(Object.keys(EVENTS) as WebhookEvent[]).map((event) => (
                                <Label key={event} className="flex items-center gap-2 font-normal">
                                    <Checkbox
                                        checked={form.data.events.includes(event)}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'events',
                                                checked ? [...form.data.events, event] : form.data.events.filter((other) => other !== event),
                                            )
                                        }
                                    />
                                    {EVENTS[event]}
                                </Label>
                            ))}
                            <InputError message={form.errors.events} />
                        </fieldset>
                        <Button disabled={form.processing}>Add webhook</Button>
                    </form>
                </CardContent>
            </Card>
        </div>
    );
}

function DeployTokens({ base, tokens, created }: { base: string; tokens: DeployTokenInfo[]; created: string | null }) {
    const box = useInView<HTMLDivElement>(created);
    const form = useForm<{ name: string; packages: boolean }>({ name: '', packages: true });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(`${base}/deploy-tokens`, { preserveScroll: true, onSuccess: () => form.reset() });
    };

    const remove = (token: DeployTokenInfo) => {
        if (window.confirm(`Delete the deploy token ${token.name}? The server that uses it can no longer read this repository.`)) {
            router.delete(`${base}/deploy-tokens/${token.id}`, { preserveScroll: true });
        }
    };

    return (
        <div className="grid items-start gap-4 lg:grid-cols-3">
            <Card className="lg:col-span-2">
                <CardHeader>
                    <CardTitle className="text-base">Deploy tokens</CardTitle>
                    <CardDescription>
                        A key for a server: it clones and fetches this repository, and installs the packages its code needs. It does nothing else. It
                        belongs to the repository, so it keeps working when whoever made it leaves the project.
                    </CardDescription>
                </CardHeader>
                <CardContent className="grid gap-4">
                    {created && (
                        <Alert role="status" ref={box} className="scroll-m-8">
                            <AlertTitle>Copy the token now</AlertTitle>
                            <AlertDescription className="grid gap-3">
                                <span>Only a hash is stored. If you lose the token, create a new one.</span>
                                <div className="flex flex-wrap gap-2">
                                    <Input
                                        readOnly
                                        value={created}
                                        aria-label="New deploy token"
                                        className="font-mono text-[13px]"
                                        onFocus={(e) => e.target.select()}
                                    />
                                    <CopyButton text={created} label="Copy token" />
                                </div>
                            </AlertDescription>
                        </Alert>
                    )}
                    {tokens.length === 0 ? (
                        <p className="text-muted-foreground text-sm">No deploy tokens yet.</p>
                    ) : (
                        <ul className="divide-y">
                            {tokens.map((token) => (
                                <li key={token.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 first:pt-0 last:pb-0">
                                    <KeyRound className="text-muted-foreground size-4" aria-hidden />
                                    <div className="min-w-0 flex-1 basis-60">
                                        <p className="text-sm font-medium break-words">{token.name}</p>
                                        <p className="text-muted-foreground text-xs">
                                            {token.packages ? 'Code and packages' : 'Code only'} · Created {formatDate(token.created_at)}
                                            {token.created_by ? ` by ${token.created_by}` : ''} ·{' '}
                                            {token.last_used_at ? `Last used ${timeAgo(token.last_used_at)}` : 'Never used'}
                                        </p>
                                    </div>
                                    <Button type="button" variant="outline" size="sm" onClick={() => remove(token)}>
                                        Delete
                                    </Button>
                                </li>
                            ))}
                        </ul>
                    )}
                </CardContent>
            </Card>

            <Card>
                <CardHeader>
                    <CardTitle className="text-base">Create a deploy token</CardTitle>
                    <CardDescription>Use it as the password when Git asks for one. The user name can be anything.</CardDescription>
                </CardHeader>
                <CardContent>
                    <form onSubmit={submit} className="grid gap-4">
                        <div className="grid gap-2">
                            <Label htmlFor="deploy-token-name">Name</Label>
                            <Input
                                id="deploy-token-name"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                placeholder="production server"
                                maxLength={60}
                                autoComplete="off"
                                required
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <label className="flex items-start gap-2 text-sm">
                            <Checkbox
                                checked={form.data.packages}
                                onCheckedChange={(checked) => form.setData('packages', checked === true)}
                                className="mt-0.5"
                            />
                            It installs packages too: the private ones of this project, and the mirrored public ones
                        </label>
                        <Button disabled={form.processing}>Create token</Button>
                    </form>
                </CardContent>
            </Card>
        </div>
    );
}
