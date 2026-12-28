import { programName } from '@/components/audit-events';
import { CopyButton } from '@/components/copy-button';
import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { ProviderButtons } from '@/components/provider-buttons';
import { RecoveryCodes } from '@/components/recovery-codes';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { formatDate, timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type SignInProvider, type SignOnIdentity } from '@/types/hub';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { usePasskeyRegister } from '@laravel/passkeys/react';
import { type FormEventHandler, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Security', href: urls.security() }];

interface TwoFactorInfo {
    enabled: boolean;
    recovery_codes_left: number;
    /** Only while the app is being set up. */
    setup: { qr: string; key: string } | null;
}

interface PasskeyInfo {
    id: number;
    name: string;
    authenticator: string | null;
    created_at: number;
    last_used_at: number | null;
}

interface SessionInfo {
    id: string;
    current: boolean;
    ip: string | null;
    agent: string | null;
    last_active_at: number;
}

interface SignOn {
    identities: SignOnIdentity[];
    providers: SignInProvider[];
}

interface Props {
    sign_on: SignOn;
    two_factor: TwoFactorInfo;
    recovery_codes: string[] | null;
    passkeys: PasskeyInfo[];
    sessions: SessionInfo[];
    required: boolean;
}

const stay = { preserveScroll: true };

/** The QR code comes from the server as an SVG that Hub draws itself. */
function Setup({ setup }: { setup: { qr: string; key: string } }) {
    const form = useForm({ code: '' });

    const confirm: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(`${urls.twoFactor()}/confirm`, { ...stay, onError: () => form.reset() });
    };

    return (
        <div className="grid gap-5 rounded-md border p-4">
            <div className="grid gap-2">
                <p className="text-sm font-medium">1. Scan this with your authenticator app</p>
                <p className="text-muted-foreground text-sm">1Password, Bitwarden, Google Authenticator, Apple Passwords: any of them works.</p>
                <img
                    src={`data:image/svg+xml;utf8,${encodeURIComponent(setup.qr)}`}
                    alt="QR code for the authenticator app"
                    className="size-48 rounded-md bg-white p-1"
                />
                <p className="text-muted-foreground text-sm">No camera? Type this key instead:</p>
                <div className="flex gap-2">
                    <Input
                        readOnly
                        value={setup.key}
                        aria-label="Key for the authenticator app"
                        className="min-w-0 flex-1 font-mono text-[13px]"
                        onFocus={(e) => e.target.select()}
                    />
                    <CopyButton text={setup.key} />
                </div>
            </div>
            <form onSubmit={confirm} className="grid gap-2">
                <Label htmlFor="two-factor-code">2. Type the six digits the app shows</Label>
                <div className="flex flex-wrap gap-2">
                    <Input
                        id="two-factor-code"
                        value={form.data.code}
                        onChange={(e) => form.setData('code', e.target.value)}
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        placeholder="123456"
                        maxLength={7}
                        className="w-32 font-mono"
                        required
                    />
                    <Button disabled={form.processing}>Turn on</Button>
                    <Button type="button" variant="ghost" onClick={() => router.delete(urls.twoFactor(), stay)}>
                        Cancel
                    </Button>
                </div>
                <InputError message={form.errors.code} />
            </form>
        </div>
    );
}

function TwoFactor({ info, codes }: { info: TwoFactorInfo; codes: string[] | null }) {
    const renew = () => {
        if (window.confirm('Make ten new recovery codes? The ones you have saved stop working.')) {
            router.post(`${urls.twoFactor()}/recovery-codes`, {}, stay);
        }
    };

    const disable = () => {
        if (window.confirm('Turn two-factor authentication off? Your password alone will open your account.')) {
            router.delete(urls.twoFactor(), stay);
        }
    };

    return (
        <section className="space-y-4">
            <div className="flex items-start justify-between gap-4">
                <HeadingSmall
                    title="Two-factor authentication"
                    description="After your password, Hub asks for a code from your phone. Whoever steals the password alone stays out."
                />
                {info.enabled && <Badge variant="outline">On</Badge>}
            </div>

            {codes && <RecoveryCodes codes={codes} />}

            {info.setup && <Setup setup={info.setup} />}

            {!info.enabled && !info.setup && <Button onClick={() => router.post(urls.twoFactor(), {}, stay)}>Set up an authenticator app</Button>}

            {info.enabled && (
                <div className="grid gap-3">
                    <p className="text-muted-foreground text-sm">
                        {info.recovery_codes_left} of your 10 recovery codes are left.
                        {info.recovery_codes_left < 4 && ' Make new ones before they run out.'}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" onClick={renew}>
                            New recovery codes
                        </Button>
                        <Button variant="outline" onClick={disable}>
                            Turn off
                        </Button>
                    </div>
                </div>
            )}
        </section>
    );
}

function Passkeys({ passkeys }: { passkeys: PasskeyInfo[] }) {
    const [name, setName] = useState('');
    const { register, isLoading, error, errorInstance, isSupported } = usePasskeyRegister({
        onSuccess: () => {
            setName('');
            router.reload({ only: ['passkeys', 'required'] });
        },
    });

    const add: FormEventHandler = (event) => {
        event.preventDefault();
        register(name);
    };

    const remove = (passkey: PasskeyInfo) => {
        if (window.confirm(`Delete ${passkey.name}? It no longer opens your account.`)) {
            router.delete(`/user/passkeys/${passkey.id}`, stay);
        }
    };

    return (
        <section className="space-y-4">
            <HeadingSmall
                title="Passkeys"
                description="Sign in with your fingerprint, your face or a security key. A passkey replaces the password and the code together, and a fake site cannot ask for it."
            />

            {passkeys.length > 0 && (
                <ul className="divide-y rounded-md border">
                    {passkeys.map((passkey) => (
                        <li key={passkey.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                            <div className="min-w-0 flex-1">
                                <p className="text-sm font-medium break-words">{passkey.name}</p>
                                <p className="text-muted-foreground text-xs">
                                    {passkey.authenticator && `${passkey.authenticator} · `}Added {formatDate(passkey.created_at)} ·{' '}
                                    {passkey.last_used_at ? `Last used ${timeAgo(passkey.last_used_at)}` : 'Never used'}
                                </p>
                            </div>
                            <Button variant="outline" size="sm" onClick={() => remove(passkey)}>
                                Delete
                            </Button>
                        </li>
                    ))}
                </ul>
            )}

            {isSupported ? (
                <form onSubmit={add} className="grid gap-2">
                    <Label htmlFor="passkey-name">Name</Label>
                    <div className="flex flex-wrap gap-2">
                        <Input
                            id="passkey-name"
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            placeholder="Which device it is: MacBook, YubiKey"
                            maxLength={60}
                            className="min-w-0 flex-1"
                            autoComplete="off"
                            required
                        />
                        <Button variant={passkeys.length > 0 ? 'outline' : 'default'} disabled={isLoading}>
                            Add a passkey
                        </Button>
                    </div>
                    <InputError message={errorInstance?.name === 'UserCancelledError' ? undefined : (error ?? undefined)} />
                </form>
            ) : (
                <p className="text-muted-foreground text-sm">This browser has no passkeys, or Hub is not open over HTTPS.</p>
            )}
        </section>
    );
}

function SignOnSection({ sign_on: { identities, providers } }: { sign_on: SignOn }) {
    const free = providers.filter((provider) => !identities.some((identity) => identity.slug === provider.slug));

    if (identities.length + free.length === 0) {
        return null;
    }

    return (
        <section className="space-y-4">
            <HeadingSmall title="Single sign-on" description="The account elsewhere that opens this one" />
            {identities.length > 0 && (
                <ul className="divide-y rounded-md border">
                    {identities.map((identity) => (
                        <li key={identity.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                            <div className="min-w-0 flex-1">
                                <p className="text-sm font-medium">{identity.name}</p>
                                <p className="text-muted-foreground text-xs break-words">
                                    {[identity.email, `Used ${timeAgo(identity.last_login_at)}`].filter(Boolean).join(' · ')}
                                </p>
                            </div>
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    window.confirm(
                                        `Untie your account from ${identity.name}? It is tied again when you sign in there with the same address.`,
                                    ) && router.delete(`/settings/sign-on/${identity.id}`, stay)
                                }
                            >
                                Untie
                            </Button>
                        </li>
                    ))}
                </ul>
            )}
            {free.length > 0 && (
                <div className="max-w-xs">
                    <ProviderButtons providers={free} verb="Connect" query="?connect=1" />
                </div>
            )}
        </section>
    );
}

function Sessions({ sessions }: { sessions: SessionInfo[] }) {
    if (sessions.length === 0) {
        return null;
    }

    return (
        <section className="space-y-4">
            <HeadingSmall title="Where you are signed in" description="The browsers that can use your account now" />
            <ul className="divide-y rounded-md border">
                {sessions.map((session) => (
                    <li key={session.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-medium break-words">{programName(session.agent) ?? 'Unknown browser'}</p>
                            <p className="text-muted-foreground text-xs">
                                {[session.ip, session.current ? null : `Active ${timeAgo(session.last_active_at)}`].filter(Boolean).join(' · ')}
                            </p>
                        </div>
                        {session.current && <Badge variant="outline">This one</Badge>}
                    </li>
                ))}
            </ul>
            {sessions.length > 1 && (
                <Button variant="outline" onClick={() => router.delete('/settings/sessions', stay)}>
                    Sign out all the others
                </Button>
            )}
        </section>
    );
}

export default function Security({ two_factor, recovery_codes, passkeys, sign_on, sessions, required }: Props) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Security" />

            <SettingsLayout>
                {required && (
                    <Alert>
                        <AlertTitle>This Hub asks everybody for more than a password</AlertTitle>
                        <AlertDescription>
                            Set up an authenticator app or add a passkey: the rest of Hub opens as soon as you have one.
                        </AlertDescription>
                    </Alert>
                )}
                <TwoFactor info={two_factor} codes={recovery_codes} />
                <Passkeys passkeys={passkeys} />
                <SignOnSection sign_on={sign_on} />
                <Sessions sessions={sessions} />
                <p className="text-muted-foreground text-sm">
                    Every sign-in and every change on this page is in your{' '}
                    <Link href={urls.activity()} className="text-foreground font-medium underline underline-offset-4">
                        activity
                    </Link>
                    .
                </p>
            </SettingsLayout>
        </AppLayout>
    );
}
