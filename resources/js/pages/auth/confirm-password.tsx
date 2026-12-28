// Components
import { Head, useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { FormEventHandler } from 'react';

import InputError from '@/components/input-error';
import { PasskeyButton } from '@/components/passkey-button';
import { ProviderButtons } from '@/components/provider-buttons';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';
import { type SignInProvider } from '@/types/hub';

interface Props {
    has_passkeys: boolean;
    has_password: boolean;
    /** Where they signed in, for who came in that way. */
    provider: SignInProvider | null;
}

export default function ConfirmPassword({ has_passkeys, has_password, provider }: Props) {
    const { data, setData, post, processing, errors, reset } = useForm({
        password: '',
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();

        post(route('password.confirm'), {
            onFinish: () => reset('password'),
        });
    };

    return (
        <AuthLayout title="Is it you?" description="What comes next can open your account or your code to others, so Hub asks once more who you are.">
            <Head title="Confirm password" />

            <form onSubmit={submit}>
                <div className="space-y-6">
                    {provider && <ProviderButtons providers={[provider]} verb="Confirm" query="?confirm=1" main />}
                    {has_password && (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="password">Password</Label>
                                <Input
                                    id="password"
                                    type="password"
                                    name="password"
                                    placeholder="Password"
                                    autoComplete="current-password"
                                    value={data.password}
                                    autoFocus={!provider}
                                    onChange={(e) => setData('password', e.target.value)}
                                />

                                <InputError message={errors.password} />
                            </div>

                            <div className="flex items-center">
                                <Button className="w-full" variant={provider ? 'outline' : 'default'} disabled={processing}>
                                    {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                                    Confirm password
                                </Button>
                            </div>
                        </>
                    )}
                    {has_passkeys && (
                        <PasskeyButton
                            label="Use a passkey"
                            routes={{ options: route('passkey.confirm-options'), submit: route('passkey.confirm') }}
                        />
                    )}
                    {!provider && !has_password && !has_passkeys && (
                        <p className="text-muted-foreground text-center text-sm">
                            Your account has no password, and the provider you signed in with is gone. Ask an administrator of this Hub for a link to
                            choose one.
                        </p>
                    )}
                </div>
            </form>
        </AuthLayout>
    );
}
