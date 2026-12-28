import { CopyButton } from '@/components/copy-button';
import InputError from '@/components/input-error';
import { CodeButton, repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { timeAgo, urls } from '@/lib/hub';
import { type RepositoryPageProps, type WebhookInfo } from '@/types/hub';
import { Head, router, useForm } from '@inertiajs/react';
import { Webhook } from 'lucide-react';
import { type FormEventHandler } from 'react';

/** A secret nobody has to think of: 32 random bytes, written in hexadecimal. */
const randomSecret = () => Array.from(crypto.getRandomValues(new Uint8Array(32)), (byte) => byte.toString(16).padStart(2, '0')).join('');

function LastDelivery({ webhook }: { webhook: WebhookInfo }) {
    if (!webhook.last_delivered_at) {
        return <Badge variant="outline">Not called yet</Badge>;
    }

    return webhook.last_error ? <Badge variant="destructive">Failed</Badge> : <Badge variant="secondary">Answered {webhook.last_status}</Badge>;
}

export default function RepositoryWebhooks({ project, repository, webhooks }: RepositoryPageProps & { webhooks: WebhookInfo[] }) {
    const address = urls.webhooks(project.slug, repository.slug);
    const form = useForm({ url: '', secret: '', branch: '' });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(address, { preserveScroll: true, onSuccess: () => form.reset() });
    };

    const remove = (webhook: WebhookInfo) => {
        if (window.confirm(`Delete the webhook to ${webhook.url}? Pushes will not be told to it any more.`)) {
            router.delete(`${address}/${webhook.id}`, { preserveScroll: true });
        }
    };

    return (
        <AppLayout breadcrumbs={[...repositoryBreadcrumbs(project, repository), { title: 'Webhooks', href: address }]}>
            <Head title={`Webhooks · ${project.name}/${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository}>
                    <CodeButton project={project} repository={repository} />
                </RepositoryTitle>

                <div className="grid items-start gap-4 lg:grid-cols-3">
                    <Card className="lg:col-span-2">
                        <CardHeader>
                            <CardTitle className="text-base">Webhooks</CardTitle>
                            <CardDescription>
                                Addresses Hub calls after every push and every commit from the web editor.{' '}
                                <a href={urls.docs('api')} className="text-foreground underline underline-offset-4">
                                    What a request contains
                                </a>
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            {webhooks.length === 0 ? (
                                <p className="text-muted-foreground text-sm">No webhooks yet.</p>
                            ) : (
                                <ul className="divide-y">
                                    {webhooks.map((webhook) => (
                                        <li key={webhook.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 first:pt-0 last:pb-0">
                                            <Webhook className="text-muted-foreground size-4" />
                                            <div className="min-w-0 flex-1 basis-64">
                                                <p className="font-mono text-[13px] font-medium break-all">{webhook.url}</p>
                                                <p className="text-muted-foreground text-xs">
                                                    {webhook.branch ? `Branch ${webhook.branch}` : 'Every branch and tag'} · Added{' '}
                                                    {timeAgo(webhook.created_at)}
                                                    {webhook.created_by ? ` by ${webhook.created_by}` : ''}
                                                    {webhook.last_delivered_at ? ` · Last called ${timeAgo(webhook.last_delivered_at)}` : ''}
                                                </p>
                                                {webhook.last_error && <p className="text-destructive text-xs">{webhook.last_error}</p>}
                                            </div>
                                            <LastDelivery webhook={webhook} />
                                            <div className="flex gap-2">
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => router.post(`${address}/${webhook.id}/ping`, {}, { preserveScroll: true })}
                                                >
                                                    Test
                                                </Button>
                                                <Button type="button" variant="outline" size="sm" onClick={() => remove(webhook)}>
                                                    Delete
                                                </Button>
                                            </div>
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
                                Every request is signed with the secret, so the other side can tell it comes from this repository.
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
                                        placeholder="https://example.com/webhooks/hub"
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
                                        <Button type="button" variant="outline" onClick={() => form.setData('secret', randomSecret())}>
                                            Generate
                                        </Button>
                                        {form.data.secret !== '' && <CopyButton text={form.data.secret} />}
                                    </div>
                                    <p className="text-muted-foreground text-xs">
                                        At least 16 characters. It is stored encrypted and never shown again: copy it to the other side before you add
                                        the webhook.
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
                                    />
                                    <InputError message={form.errors.branch} />
                                </div>
                                <Button disabled={form.processing}>Add webhook</Button>
                            </form>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}
