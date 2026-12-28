import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { CopyButton } from '@/components/repository';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { formatDate, timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type AccessTokenInfo } from '@/types/hub';
import { Head, router, useForm } from '@inertiajs/react';
import { type FormEventHandler } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Access tokens', href: urls.tokens() }];

const expiries = [
    { value: '30', label: '30 days' },
    { value: '7', label: '7 days' },
    { value: '90', label: '90 days' },
    { value: '365', label: '1 year' },
    { value: 'never', label: 'No expiration' },
];

export default function Tokens({ tokens, new_token }: { tokens: AccessTokenInfo[]; new_token: string | null }) {
    const form = useForm<{ name: string; expires_in: string; api: boolean }>({ name: '', expires_in: '30', api: false });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.transform((data) => ({ name: data.name, api: data.api, expires_in: data.expires_in === 'never' ? null : Number(data.expires_in) }));
        form.post(urls.tokens(), { preserveScroll: true, onSuccess: () => form.reset('name', 'api') });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Access tokens" />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall title="Access tokens" description="Use a token as the password when Git asks you to sign in over HTTPS" />

                    {new_token && (
                        <Alert>
                            <AlertTitle>Copy your token now</AlertTitle>
                            <AlertDescription className="grid gap-3">
                                <span>Only a hash is stored. If you lose the token, create a new one.</span>
                                <div className="flex flex-wrap gap-2">
                                    <Input
                                        readOnly
                                        value={new_token}
                                        aria-label="New access token"
                                        className="font-mono text-[13px]"
                                        onFocus={(e) => e.target.select()}
                                    />
                                    <CopyButton text={new_token} label="Copy token" />
                                </div>
                            </AlertDescription>
                        </Alert>
                    )}

                    <form onSubmit={submit} className="space-y-6">
                        <div className="grid gap-2">
                            <Label htmlFor="token-name">Name</Label>
                            <Input
                                id="token-name"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                placeholder="laptop"
                                required
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="token-expiry">Expiration</Label>
                            <Select value={form.data.expires_in} onValueChange={(value) => form.setData('expires_in', value)}>
                                <SelectTrigger id="token-expiry">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {expiries.map((expiry) => (
                                        <SelectItem key={expiry.value} value={expiry.value}>
                                            {expiry.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={form.errors.expires_in} />
                        </div>
                        <div className="grid gap-2">
                            <div className="flex items-start gap-3">
                                <Checkbox
                                    id="token-api"
                                    checked={form.data.api}
                                    onCheckedChange={(checked) => form.setData('api', checked === true)}
                                    aria-describedby="token-api-help"
                                />
                                <div className="grid gap-1">
                                    <Label htmlFor="token-api">Use the API too</Label>
                                    <p id="token-api-help" className="text-muted-foreground text-sm">
                                        For a tool that works in your name, such as Cipi: it can read your projects and, where you are an owner or a
                                        maintainer, add deploy tokens and webhooks. Without it the token is for Git and packages.
                                    </p>
                                </div>
                            </div>
                            <InputError message={form.errors.api} />
                        </div>
                        <Button disabled={form.processing}>Create token</Button>
                    </form>

                    <div className="space-y-3">
                        <HeadingSmall title="Your tokens" description="A token can do with Git everything you can do in your projects" />
                        {tokens.length === 0 ? (
                            <p className="text-muted-foreground text-sm">You have no tokens.</p>
                        ) : (
                            <ul className="divide-y rounded-md border">
                                {tokens.map((token) => (
                                    <li key={token.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                                        <div className="min-w-0 flex-1">
                                            <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                                                {token.name}
                                                {token.api && <Badge variant="secondary">API</Badge>}
                                                {token.expired && <Badge variant="destructive">Expired</Badge>}
                                            </p>
                                            <p className="text-muted-foreground text-xs">
                                                Created {formatDate(token.created_at)} ·{' '}
                                                {token.last_used_at ? `Last used ${timeAgo(token.last_used_at)}` : 'Never used'} ·{' '}
                                                {token.expires_at ? `Expires ${formatDate(token.expires_at)}` : 'No expiration'}
                                            </p>
                                        </div>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => router.delete(`${urls.tokens()}/${token.id}`, { preserveScroll: true })}
                                        >
                                            Revoke
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
