import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { type SignInProvider } from '@/types/hub';
import { usePage } from '@inertiajs/react';
import { LogIn } from 'lucide-react';

/**
 * One button for each provider of single sign-on. They are plain links: the
 * browser leaves Hub, and a visit of Inertia cannot.
 */
export function ProviderButtons({
    providers,
    verb = 'Continue',
    query = '',
    main = false,
}: {
    providers: SignInProvider[];
    verb?: string;
    /** What goes after the address, with its question mark. */
    query?: string;
    /** Whether they are what the page is for. */
    main?: boolean;
}) {
    const { errors } = usePage().props;

    return (
        <div className="grid gap-2">
            {providers.map((provider) => (
                <Button key={provider.slug} variant={main ? 'default' : 'outline'} className="w-full" asChild>
                    <a href={`/auth/sso/${provider.slug}${query}`}>
                        <LogIn aria-hidden />
                        {verb} with {provider.name}
                    </a>
                </Button>
            ))}
            <InputError message={errors.sso} className="text-center" />
        </div>
    );
}

export function Or() {
    return (
        <div className="text-muted-foreground flex items-center gap-3 text-xs">
            <span className="bg-border h-px flex-1" />
            or
            <span className="bg-border h-px flex-1" />
        </div>
    );
}
