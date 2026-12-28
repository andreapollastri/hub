import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { usePasskeyVerify } from '@laravel/passkeys/react';
import { KeyRound, LoaderCircle } from 'lucide-react';

interface Props {
    label: string;
    /** Offer the passkeys in the list of the browser under the e-mail field too. */
    autofill?: boolean;
    remember?: boolean;
    routes?: { options: string; submit: string };
}

/** Sign in, or prove it is you, with a passkey. Shows nothing in a browser that has none. */
export function PasskeyButton({ label, autofill = false, remember = false, routes }: Props) {
    const { verify, isLoading, error, errorInstance, isSupported } = usePasskeyVerify({
        autofill,
        remember: () => remember,
        routes,
        // A new session has a new CSRF token: load the page again rather than visit it.
        onSuccess: ({ redirect }) => window.location.assign(redirect ?? '/dashboard'),
    });

    if (!isSupported) {
        return null;
    }

    return (
        <div className="grid gap-2">
            <Button type="button" variant="outline" className="w-full" disabled={isLoading} onClick={verify}>
                {isLoading ? <LoaderCircle className="animate-spin" /> : <KeyRound />}
                {label}
            </Button>
            {/* Closing the window of the browser is a choice, not an error. */}
            <InputError message={errorInstance?.name === 'UserCancelledError' ? undefined : (error ?? undefined)} />
        </div>
    );
}
