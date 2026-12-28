import { CopyButton } from '@/components/copy-button';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Input } from '@/components/ui/input';
import { useInView } from '@/hooks/use-in-view';
import { type SharedData } from '@/types';
import { usePage } from '@inertiajs/react';

/** A link that opens an account, shown once on the page it was asked from. */
export function SecretLink() {
    const { secret_link: made } = usePage<SharedData>().props;
    const box = useInView<HTMLDivElement>(made && (made.link ?? made.title));

    if (!made) {
        return null;
    }

    return (
        <Alert role="status" ref={box} className="scroll-m-8">
            <AlertTitle>{made.title}</AlertTitle>
            {made.link && (
                <AlertDescription className="grid gap-3">
                    <span>
                        {made.mailed
                            ? 'It was sent by email. You can also hand it over yourself.'
                            : 'This Hub does not send email: hand it over yourself.'}{' '}
                        {made.until} Whoever has the link can use it, and it is shown only now.
                    </span>
                    <div className="flex flex-wrap gap-2">
                        <Input
                            readOnly
                            value={made.link}
                            aria-label={made.title}
                            className="min-w-0 flex-1 font-mono text-[13px]"
                            onFocus={(e) => e.target.select()}
                        />
                        <CopyButton text={made.link} label="Copy link" />
                    </div>
                </AlertDescription>
            )}
        </Alert>
    );
}
