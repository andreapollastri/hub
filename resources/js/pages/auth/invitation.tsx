import { Head, useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { type FormEventHandler } from 'react';

import InputError from '@/components/input-error';
import { Or, ProviderButtons } from '@/components/provider-buttons';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';
import { type SignInProvider } from '@/types/hub';

interface Props {
    token: string;
    invitation: { email: string; name: string | null; by: string | null; projects: string[] } | null;
    signed_in_as: string | null;
    providers: SignInProvider[];
    /** Whether a new account can have a password. */
    passwords: boolean;
}

export default function AcceptInvitation({ token, invitation, signed_in_as, providers, passwords }: Props) {
    const { data, setData, post, processing, errors, reset } = useForm({ name: invitation?.name ?? '', password: '', password_confirmation: '' });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        post(`/invitation/${token}`, { onFinish: () => reset('password', 'password_confirmation') });
    };

    if (invitation === null) {
        return (
            <AuthLayout title="This invitation does not work" description="It has expired, or somebody used it already.">
                <Head title="Invitation" />
                <p className="text-muted-foreground text-center text-sm">
                    Ask whoever invited you for a new link. If you have an account, <TextLink href="/login">sign in</TextLink>.
                </p>
            </AuthLayout>
        );
    }

    const elsewhere = signed_in_as === null && providers.length > 0;
    const to = invitation.projects.length > 0 ? invitation.projects.join(', ') : 'this Hub';

    return (
        <AuthLayout
            title={`You are invited to ${to}`}
            description={
                (invitation.by ? `${invitation.by} invited you. ` : '') +
                (signed_in_as
                    ? 'You have an account already.'
                    : passwords
                      ? 'Choose a password and your account is ready.'
                      : 'Sign in and your account is ready.')
            }
        >
            <Head title="Invitation" />
            {elsewhere && <ProviderButtons providers={providers} query={`?invitation=${token}`} main />}
            {elsewhere && passwords && <Or />}
            {(signed_in_as || passwords) && (
                <form className="flex flex-col gap-6" onSubmit={submit}>
                    {signed_in_as ? (
                        <>
                            <p className="text-center text-sm">
                                You are signed in as <span className="font-medium">{signed_in_as}</span>: the projects will be added to this account.
                            </p>
                            <InputError message={errors.name} className="text-center" />
                        </>
                    ) : (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="email">Email address</Label>
                                <Input id="email" type="email" value={invitation.email} readOnly disabled autoComplete="username" />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="name">Name</Label>
                                <Input
                                    id="name"
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    autoComplete="name"
                                    placeholder="Full name"
                                    required
                                    autoFocus={!elsewhere}
                                />
                                <InputError message={errors.name} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="password">Password</Label>
                                <Input
                                    id="password"
                                    type="password"
                                    value={data.password}
                                    onChange={(e) => setData('password', e.target.value)}
                                    autoComplete="new-password"
                                    required
                                />
                                <InputError message={errors.password} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="password_confirmation">Password, again</Label>
                                <Input
                                    id="password_confirmation"
                                    type="password"
                                    value={data.password_confirmation}
                                    onChange={(e) => setData('password_confirmation', e.target.value)}
                                    autoComplete="new-password"
                                    required
                                />
                            </div>
                        </>
                    )}
                    <Button className="w-full" variant={elsewhere ? 'outline' : 'default'} disabled={processing}>
                        {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                        Accept the invitation
                    </Button>
                </form>
            )}
        </AuthLayout>
    );
}
