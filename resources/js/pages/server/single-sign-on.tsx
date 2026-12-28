import { CopyButton } from '@/components/copy-button';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { plural, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type Option } from '@/types/hub';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Plus, X } from 'lucide-react';
import { type FormEventHandler, type ReactNode, useState } from 'react';

type Rule = { value: string; role: string };

interface Provider {
    /** Null for the one of .env, which is not changed from here. */
    id: number | null;
    slug: string;
    name: string;
    preset: string;
    issuer: string;
    client_id: string;
    has_secret: boolean;
    scopes: string;
    email_claim: string;
    enabled: boolean;
    trust_email: boolean;
    create_users: boolean;
    allowed_domains: string;
    default_role: string | null;
    role_claim: string | null;
    role_map: Rule[];
    sync_roles: boolean;
    requires_second_factor: boolean;
    logout_at_provider: boolean;
    callback_url: string;
    launch_url: string;
    from_environment: boolean;
    people: number;
}

interface Preset {
    id: string;
    name: string;
    issuer: string;
    scopes: string;
    email_claim: string;
    role_claim: string | null;
}

interface Props {
    providers: Provider[];
    presets: Preset[];
    roles: Option[];
    only: boolean;
    callback_pattern: string;
    tested: { slug: string; works: boolean; message: string } | null;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Single sign-on', href: urls.singleSignOn() }];
const stay = { preserveScroll: true };

export default function SingleSignOn({ providers, presets, roles, only, callback_pattern, tested }: Props) {
    const { errors } = usePage().props;
    // null: closed; 'new': an empty form
    const [editing, setEditing] = useState<Provider | 'new' | null>(null);
    const usable = providers.some((provider) => provider.enabled);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Single sign-on" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Single sign-on</h1>
                        <p className="text-muted-foreground max-w-2xl text-sm">
                            People sign in with the account they have elsewhere: Checkin, Microsoft Entra ID, Google, Okta, Keycloak, or anything else
                            that speaks OpenID Connect.{' '}
                            <a href={urls.docs('sso')} className="underline underline-offset-4">
                                How it works
                            </a>
                        </p>
                    </div>
                    <Button size="sm" onClick={() => setEditing('new')}>
                        <Plus aria-hidden />
                        Add provider
                    </Button>
                </div>

                {tested && (
                    <Alert variant={tested.works ? 'default' : 'destructive'}>
                        <AlertTitle>{tested.works ? 'It works' : 'It does not work yet'}</AlertTitle>
                        <AlertDescription>{tested.message}</AlertDescription>
                    </Alert>
                )}

                {providers.length === 0 ? (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">No provider yet</CardTitle>
                            <CardDescription>
                                Register Hub there first, with this address to come back to:{' '}
                                <span className="font-mono text-[13px] break-all">{callback_pattern}</span>. In the place of{' '}
                                <span className="font-mono text-[13px]">{'{name}'}</span> goes the name you give it here, in small letters: checkin
                                for Checkin.
                            </CardDescription>
                        </CardHeader>
                    </Card>
                ) : (
                    <div className="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
                        {providers.map((provider) => (
                            <ProviderCard key={provider.slug} provider={provider} onEdit={() => setEditing(provider)} />
                        ))}
                    </div>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Single sign-on only</CardTitle>
                        <CardDescription className="max-w-2xl">
                            Passwords and passkeys stay for administrators alone, as the way in when the provider is down. They find the form at{' '}
                            <span className="font-mono text-[13px]">/login?local=1</span>. Access tokens and SSH keys are not touched.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-2">
                        <Label className="flex items-center gap-2 font-normal">
                            <Checkbox
                                checked={only && usable}
                                disabled={!usable}
                                onCheckedChange={(checked) => router.put(`${urls.singleSignOn()}/only`, { only: checked === true }, stay)}
                            />
                            Everybody else signs in with a provider
                        </Label>
                        {!usable && <p className="text-muted-foreground text-xs">Add a provider and turn it on first.</p>}
                        <InputError message={errors.only} />
                    </CardContent>
                </Card>
            </div>

            <Dialog open={editing !== null} onOpenChange={(open) => !open && setEditing(null)}>
                {editing !== null && (
                    <ProviderForm
                        key={editing === 'new' ? 'new' : editing.id}
                        provider={editing === 'new' ? null : editing}
                        presets={presets}
                        roles={roles}
                        onDone={() => setEditing(null)}
                    />
                )}
            </Dialog>
        </AppLayout>
    );
}

function ProviderCard({ provider, onEdit }: { provider: Provider; onEdit: () => void }) {
    const remove = () => {
        const people = provider.people === 0 ? '' : ` ${plural(provider.people, 'person', 'people')} signed in with it: they keep their accounts.`;

        if (window.confirm(`Remove ${provider.name}?${people} Whoever has no password can get one with a link, from their page under People.`)) {
            router.delete(`${urls.singleSignOn()}/${provider.id}`, stay);
        }
    };

    return (
        <Card className="min-w-0">
            <CardHeader>
                <CardTitle className="flex flex-wrap items-center gap-2 text-xl">
                    {provider.name}
                    <Badge variant="secondary">{provider.enabled ? 'On' : 'Off'}</Badge>
                    {provider.from_environment && <Badge variant="outline">Written in .env</Badge>}
                </CardTitle>
                <CardDescription className="break-all">{provider.issuer}</CardDescription>
            </CardHeader>
            <CardContent className="grid gap-4 text-sm">
                <Address label="Address to come back to" value={provider.callback_url} />
                <Address label="Address for its launcher" value={provider.launch_url} />
                <ul className="text-muted-foreground list-disc space-y-1 pl-4">
                    <li>{provider.create_users ? 'Makes an account for who has none' : 'Lets in who has an account or an invitation'}</li>
                    {provider.allowed_domains !== '' && <li>Only addresses of {provider.allowed_domains}</li>}
                    {provider.role_claim && (
                        <li>
                            Says who is an administrator, in <span className="font-mono text-[13px]">{provider.role_claim}</span>
                            {provider.sync_roles ? ', at every sign-in' : ', when the account is made'}
                        </li>
                    )}
                    <li>{provider.requires_second_factor ? 'Hub still asks for its second factor' : 'Answers for the second factor too'}</li>
                    <li>
                        {provider.people === 0
                            ? 'Nobody has signed in with it yet'
                            : `${plural(provider.people, 'person', 'people')} signed in with it`}
                    </li>
                </ul>
                <div className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" onClick={() => router.post(`${urls.singleSignOn()}/${provider.slug}/test`, {}, stay)}>
                        Ask it now
                    </Button>
                    {!provider.from_environment && (
                        <>
                            <Button size="sm" variant="outline" onClick={onEdit}>
                                Edit
                            </Button>
                            <Button size="sm" variant="outline" onClick={remove}>
                                Remove
                            </Button>
                        </>
                    )}
                </div>
            </CardContent>
        </Card>
    );
}

function Address({ label, value }: { label: string; value: string }) {
    return (
        <div className="grid min-w-0 gap-1">
            <p className="text-muted-foreground text-xs">{label}</p>
            <div className="bg-muted flex items-center gap-2 rounded-md py-1 pr-1 pl-2">
                <code className="min-w-0 flex-1 font-mono text-xs break-all">{value}</code>
                <CopyButton text={value} />
            </div>
        </div>
    );
}

function ProviderForm({ provider, presets, roles, onDone }: { provider: Provider | null; presets: Preset[]; roles: Option[]; onDone: () => void }) {
    const first = presets[0];
    const form = useForm({
        preset: provider?.preset ?? first.id,
        name: provider?.name ?? first.name,
        issuer: provider?.issuer ?? first.issuer,
        client_id: provider?.client_id ?? '',
        client_secret: '',
        scopes: provider?.scopes ?? first.scopes,
        email_claim: provider?.email_claim ?? first.email_claim,
        enabled: provider?.enabled ?? true,
        trust_email: provider?.trust_email ?? false,
        create_users: provider?.create_users ?? false,
        allowed_domains: provider?.allowed_domains ?? '',
        default_role: provider?.default_role ?? 'member',
        role_claim: provider?.role_claim ?? first.role_claim ?? '',
        role_map: provider?.role_map ?? ([] as Rule[]),
        sync_roles: provider?.sync_roles ?? false,
        requires_second_factor: provider?.requires_second_factor ?? false,
        logout_at_provider: provider?.logout_at_provider ?? false,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const { data, setData } = form;

    const choose = (id: string) => {
        const preset = presets.find((one) => one.id === id) ?? first;
        const untouched = data.name === '' || presets.some((one) => one.name === data.name);

        setData({
            ...data,
            preset: preset.id,
            name: untouched ? (preset.id === 'custom' ? '' : preset.name) : data.name,
            issuer: provider ? data.issuer : preset.issuer,
            scopes: preset.scopes,
            email_claim: preset.email_claim,
            role_claim: preset.role_claim ?? '',
        });
    };

    const setRule = (index: number, rule: Partial<Rule>) =>
        setData(
            'role_map',
            data.role_map.map((one, position) => (position === index ? { ...one, ...rule } : one)),
        );

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        const options = { ...stay, onSuccess: onDone };

        if (provider) {
            form.put(`${urls.singleSignOn()}/${provider.id}`, options);
        } else {
            form.post(urls.singleSignOn(), options);
        }
    };

    return (
        <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-xl">
            <DialogHeader>
                <DialogTitle>{provider ? `Edit ${provider.name}` : 'Add provider'}</DialogTitle>
                <DialogDescription>Hub asks it for its configuration as soon as you save, and says whether it answers.</DialogDescription>
            </DialogHeader>
            <form onSubmit={submit} className="grid min-w-0 gap-6">
                <div className="grid min-w-0 gap-4">
                    <div className="grid items-start gap-4 sm:grid-cols-2">
                        <Field label="Provider" id="preset" error={errors.preset}>
                            <Select value={data.preset} onValueChange={choose}>
                                <SelectTrigger id="preset" className="w-full">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {presets.map((preset) => (
                                        <SelectItem key={preset.id} value={preset.id}>
                                            {preset.id === 'custom' ? 'Another one' : preset.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field label="Name" id="name" error={errors.name} hint="What the button says.">
                            <Input id="name" value={data.name} onChange={(event) => setData('name', event.target.value)} maxLength={120} required />
                        </Field>
                    </div>
                    <Field
                        label="Address"
                        id="issuer"
                        error={errors.issuer}
                        hint="The issuer. Its configuration is under it, in /.well-known/openid-configuration."
                    >
                        <Input
                            id="issuer"
                            value={data.issuer}
                            onChange={(event) => setData('issuer', event.target.value)}
                            placeholder="https://checkin.example.com"
                            autoComplete="off"
                            required
                        />
                    </Field>
                    <div className="grid items-start gap-4 sm:grid-cols-2">
                        <Field label="Client ID" id="client_id" error={errors.client_id}>
                            <Input
                                id="client_id"
                                value={data.client_id}
                                onChange={(event) => setData('client_id', event.target.value)}
                                autoComplete="off"
                                required
                            />
                        </Field>
                        <Field
                            label="Client secret"
                            id="client_secret"
                            error={errors.client_secret}
                            hint={provider?.has_secret ? 'Empty keeps the one there is.' : 'Empty for a public client.'}
                        >
                            <Input
                                id="client_secret"
                                type="password"
                                value={data.client_secret}
                                onChange={(event) => setData('client_secret', event.target.value)}
                                autoComplete="new-password"
                            />
                        </Field>
                    </div>
                    <div className="grid items-start gap-4 sm:grid-cols-2">
                        <Field label="Scopes" id="scopes" error={errors.scopes}>
                            <Input id="scopes" value={data.scopes} onChange={(event) => setData('scopes', event.target.value)} required />
                        </Field>
                        <Field label="Claim with the address" id="email_claim" error={errors.email_claim}>
                            <Input
                                id="email_claim"
                                value={data.email_claim}
                                onChange={(event) => setData('email_claim', event.target.value)}
                                required
                            />
                        </Field>
                    </div>
                </div>

                <fieldset className="grid min-w-0 gap-4">
                    <legend className="mb-4 text-sm font-medium">Who gets in</legend>
                    <Choice
                        checked={data.create_users}
                        onChange={(checked) => setData('create_users', checked)}
                        title="Make an account for who has none"
                        text="Otherwise only people with an account or an invitation get in."
                    />
                    <Choice
                        checked={data.trust_email}
                        onChange={(checked) => setData('trust_email', checked)}
                        title="Believe the address also when it does not say that it checked it"
                        text="Only for a provider where nobody can write the address of somebody else."
                    />
                    <Field label="Only these domains" id="allowed_domains" error={errors.allowed_domains} hint="Separated by commas. Empty for any.">
                        <Input
                            id="allowed_domains"
                            value={data.allowed_domains}
                            onChange={(event) => setData('allowed_domains', event.target.value)}
                            placeholder="example.com"
                        />
                    </Field>
                </fieldset>

                <fieldset className="grid min-w-0 gap-4">
                    <legend className="mb-1 text-sm font-medium">Who is an administrator</legend>
                    <p className="text-muted-foreground text-xs">What people do in each project is decided in Hub, never by the provider.</p>
                    <div className="grid items-start gap-4 sm:grid-cols-2">
                        <Field label="A new account is" id="default_role" error={errors.default_role}>
                            <RoleOf id="default_role" roles={roles} value={data.default_role} onChange={(role) => setData('default_role', role)} />
                        </Field>
                        <Field label="Claim with roles or groups" id="role_claim" error={errors.role_claim} hint="Empty if it sends none.">
                            <Input
                                id="role_claim"
                                value={data.role_claim}
                                onChange={(event) => setData('role_claim', event.target.value)}
                                placeholder="groups"
                            />
                        </Field>
                    </div>
                    {data.role_claim !== '' && (
                        <>
                            <div className="grid gap-2">
                                {data.role_map.map((rule, index) => (
                                    <div key={index} className="grid gap-1">
                                        <div className="flex items-center gap-2">
                                            <Input
                                                aria-label="Value"
                                                placeholder="admin"
                                                value={rule.value}
                                                onChange={(event) => setRule(index, { value: event.target.value })}
                                                className="min-w-0 flex-1"
                                                required
                                            />
                                            <RoleOf label="Means" roles={roles} value={rule.role} onChange={(role) => setRule(index, { role })} />
                                            <Button
                                                type="button"
                                                size="icon"
                                                variant="ghost"
                                                aria-label="Remove the rule"
                                                onClick={() =>
                                                    setData(
                                                        'role_map',
                                                        data.role_map.filter((_, position) => position !== index),
                                                    )
                                                }
                                            >
                                                <X aria-hidden />
                                            </Button>
                                        </div>
                                        <InputError message={errors[`role_map.${index}.value`] ?? errors[`role_map.${index}.role`]} />
                                    </div>
                                ))}
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    className="w-fit"
                                    onClick={() => setData('role_map', [...data.role_map, { value: 'admin', role: 'admin' }])}
                                >
                                    <Plus aria-hidden />
                                    Add rule
                                </Button>
                                <p className="text-muted-foreground text-xs">
                                    What a value of the claim means here. The first one that matches counts.
                                </p>
                            </div>
                            <Choice
                                checked={data.sync_roles}
                                onChange={(checked) => setData('sync_roles', checked)}
                                title="Follow it at every sign-in"
                                text="Otherwise the rules count only when the account is made. The only administrator stays one."
                            />
                        </>
                    )}
                </fieldset>

                <fieldset className="grid min-w-0 gap-4">
                    <legend className="mb-4 text-sm font-medium">The session</legend>
                    <Choice
                        checked={data.requires_second_factor}
                        onChange={(checked) => setData('requires_second_factor', checked)}
                        title="Ask for the second factor of Hub too"
                        text="Otherwise the provider answers for it."
                    />
                    <Choice
                        checked={data.logout_at_provider}
                        onChange={(checked) => setData('logout_at_provider', checked)}
                        title="Sign out there too"
                        text="Who signs out of Hub signs out of the provider, when it can do that."
                    />
                    <Choice
                        checked={data.enabled}
                        onChange={(checked) => setData('enabled', checked)}
                        title="On"
                        text="Its button is on the sign-in page."
                    />
                </fieldset>

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onDone}>
                        Cancel
                    </Button>
                    <Button disabled={form.processing}>{form.processing ? 'Asking it…' : 'Save'}</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    );
}

function Field({ label, id, hint, error, children }: { label: string; id: string; hint?: string; error?: string; children: ReactNode }) {
    return (
        <div className="grid min-w-0 gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            {error ? <InputError message={error} /> : hint && <p className="text-muted-foreground text-xs">{hint}</p>}
        </div>
    );
}

function Choice({ title, text, checked, onChange }: { title: string; text: string; checked: boolean; onChange: (checked: boolean) => void }) {
    return (
        <Label className="flex items-start gap-2 font-normal">
            <Checkbox checked={checked} onCheckedChange={(value) => onChange(value === true)} />
            <span className="grid gap-1">
                <span>{title}</span>
                <span className="text-muted-foreground text-xs leading-normal">{text}</span>
            </span>
        </Label>
    );
}

function RoleOf({
    id,
    label,
    roles,
    value,
    onChange,
}: {
    id?: string;
    label?: string;
    roles: Option[];
    value: string;
    onChange: (role: string) => void;
}) {
    return (
        <Select value={value} onValueChange={onChange}>
            <SelectTrigger id={id} aria-label={label} className={id ? 'w-full' : 'w-48 shrink-0'}>
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                {roles.map((role) => (
                    <SelectItem key={role.value} value={role.value}>
                        {role.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}
