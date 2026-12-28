import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { NewToken } from '@/components/new-token';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { formatDate, timeAgo, urls } from '@/lib/hub';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { type AccessTokenInfo, type TokenAccessOption } from '@/types/hub';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { type FormEventHandler } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Access tokens', href: urls.tokens() }];

const expiries = [
    { value: '30', label: '30 days' },
    { value: '7', label: '7 days' },
    { value: '90', label: '90 days' },
    { value: '365', label: '1 year' },
    { value: 'never', label: 'No expiration' },
];

interface Props {
    tokens: AccessTokenInfo[];
    access: TokenAccessOption[];
    projects: { id: number; name: string }[];
}

export default function Tokens({ tokens, access, projects }: Props) {
    const { new_token, auth } = usePage<SharedData>().props;
    const form = useForm({ name: '', expires_in: '30', access: access[0].value, project: 'all', packages: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const packagesError = errors.packages ?? Object.entries(errors).find(([field]) => field.startsWith('packages.'))?.[1];

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.transform(
            (data) =>
                ({
                    ...data,
                    expires_in: data.expires_in === 'never' ? null : Number(data.expires_in),
                    project: data.project === 'all' ? null : Number(data.project),
                    packages: data.access === 'packages' ? data.packages.split(/[\s,]+/).filter(Boolean) : [],
                }) as unknown as typeof data,
        );
        form.post(urls.tokens(), { preserveScroll: true, onSuccess: () => form.reset('name', 'packages') });
    };

    const revoke = (token: AccessTokenInfo) => {
        if (window.confirm(`Revoke ${token.name}? Whatever uses it stops working at once.`)) {
            router.delete(`${urls.tokens()}/${token.id}`, { preserveScroll: true });
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Access tokens" />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall
                        title="Access tokens"
                        description="A token is a password for a program. Git and scripts sign in with one, so the password of your account never leaves the browser."
                    />

                    <dl className="bg-muted/50 grid gap-x-6 gap-y-3 rounded-md border p-4 text-sm sm:grid-cols-[auto_1fr]">
                        <dt className="font-medium">When Git asks for a user name</dt>
                        <dd className="font-mono text-[13px] break-all">{auth.user.email}</dd>
                        <dt className="font-medium">When Git asks for a password</dt>
                        <dd>a token, not the password of your account</dd>
                        <dt className="font-medium">When a program uses the API</dt>
                        <dd className="font-mono text-[13px]">Authorization: Bearer hub_pat_…</dd>
                    </dl>

                    {new_token && <NewToken token={new_token} />}

                    <form onSubmit={submit} className="space-y-6">
                        <fieldset className="grid gap-2">
                            <legend className="mb-2 text-sm font-medium">What is it for?</legend>
                            {access.map((option) => (
                                <label
                                    key={option.value}
                                    className={cn(
                                        'flex cursor-pointer items-start gap-3 rounded-md border p-3 has-focus-visible:ring-2',
                                        form.data.access === option.value && 'border-foreground bg-muted/50',
                                    )}
                                >
                                    <input
                                        type="radio"
                                        name="access"
                                        value={option.value}
                                        checked={form.data.access === option.value}
                                        onChange={() => form.setData('access', option.value)}
                                        className="accent-foreground mt-1"
                                    />
                                    <span className="grid gap-0.5 text-sm">
                                        <span className="font-medium">{option.purpose}</span>
                                        <span className="text-muted-foreground">{option.description}</span>
                                    </span>
                                </label>
                            ))}
                            <InputError message={form.errors.access} />
                        </fieldset>
                        <div className="grid gap-2">
                            <Label htmlFor="token-name">Name</Label>
                            <Input
                                id="token-name"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                placeholder="Where it will live: laptop, web server, Studio"
                                required
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        {form.data.access === 'packages' && (
                            <div className="grid gap-2">
                                <Label htmlFor="token-packages">Only these packages</Label>
                                <Input
                                    id="token-packages"
                                    value={form.data.packages}
                                    onChange={(e) => form.setData('packages', e.target.value)}
                                    placeholder="acme/invoice-pdf acme/ui-*"
                                    autoComplete="off"
                                />
                                <p className="text-muted-foreground text-xs">
                                    Names with a space between them; * stands for anything. Leave it empty for every package you can install.
                                </p>
                                <InputError message={packagesError} />
                            </div>
                        )}
                        {projects.length > 0 && (
                            <div className="grid gap-2">
                                <Label htmlFor="token-project">Projects</Label>
                                <Select value={form.data.project} onValueChange={(value) => form.setData('project', value)}>
                                    <SelectTrigger id="token-project">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">All of yours, also the ones to come</SelectItem>
                                        {projects.map((project) => (
                                            <SelectItem key={project.id} value={String(project.id)}>
                                                {project.name} only
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={form.errors.project} />
                            </div>
                        )}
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
                        <Button disabled={form.processing}>Create token</Button>
                    </form>

                    <div className="space-y-3">
                        <HeadingSmall title="Your tokens" description="None of them can do more than your role in a project" />
                        {tokens.length === 0 ? (
                            <p className="text-muted-foreground text-sm">You have no tokens.</p>
                        ) : (
                            <ul className="divide-y rounded-md border">
                                {tokens.map((token) => (
                                    <li key={token.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                                        <div className="min-w-0 flex-1">
                                            <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                                                {token.name}
                                                <Badge variant="secondary">{token.access}</Badge>
                                                {token.project && <Badge variant="outline">{token.project} only</Badge>}
                                                {token.expired && <Badge variant="destructive">Expired</Badge>}
                                            </p>
                                            <p className="text-muted-foreground text-xs">
                                                Created {formatDate(token.created_at)} ·{' '}
                                                {token.last_used_at ? `Last used ${timeAgo(token.last_used_at)}` : 'Never used'} ·{' '}
                                                {token.expires_at ? `Expires ${formatDate(token.expires_at)}` : 'No expiration'}
                                            </p>
                                            {token.packages && (
                                                <p className="text-muted-foreground font-mono text-xs break-words">{token.packages.join(' ')}</p>
                                            )}
                                        </div>
                                        <Button type="button" variant="outline" size="sm" onClick={() => revoke(token)}>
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
