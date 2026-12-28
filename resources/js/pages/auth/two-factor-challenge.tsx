import { Head, useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { type FormEventHandler, useState } from 'react';

import InputError from '@/components/input-error';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';

export default function TwoFactorChallenge() {
    const [recovery, setRecovery] = useState(false);
    const { data, setData, post, processing, errors, reset, clearErrors } = useForm({ code: '' });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        post(route('two-factor.login'), { onError: () => reset('code') });
    };

    return (
        <AuthLayout
            title={recovery ? 'Use a recovery code' : 'Enter your code'}
            description={
                recovery
                    ? 'One of the codes you saved when you turned two-factor authentication on. It works once.'
                    : 'Open the authenticator app on your phone and type the six digits it shows for this Hub.'
            }
        >
            <Head title="Two-factor authentication" />

            <form onSubmit={submit} className="grid gap-6">
                <div className="grid gap-2">
                    <Label htmlFor="code">{recovery ? 'Recovery code' : 'Code'}</Label>
                    <Input
                        key={recovery ? 'recovery' : 'app'}
                        id="code"
                        value={data.code}
                        onChange={(e) => setData('code', e.target.value)}
                        inputMode={recovery ? 'text' : 'numeric'}
                        autoComplete={recovery ? 'off' : 'one-time-code'}
                        placeholder={recovery ? 'xxxxx-xxxxx-xxxxx' : '123456'}
                        className="font-mono"
                        maxLength={recovery ? 40 : 7}
                        autoFocus
                        required
                    />
                    <InputError message={errors.code} />
                </div>

                <Button className="w-full" disabled={processing}>
                    {processing && <LoaderCircle className="animate-spin" />}
                    Sign in
                </Button>

                <div className="text-muted-foreground flex flex-wrap justify-between gap-2 text-sm">
                    <button
                        type="button"
                        className="hover:text-foreground cursor-pointer underline underline-offset-4"
                        onClick={() => {
                            setRecovery(!recovery);
                            reset('code');
                            clearErrors();
                        }}
                    >
                        {recovery ? 'Use the app' : 'I do not have my phone'}
                    </button>
                    <TextLink href={route('login')}>Back to sign in</TextLink>
                </div>
            </form>
        </AuthLayout>
    );
}
