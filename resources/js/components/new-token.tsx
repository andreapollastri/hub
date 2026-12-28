import { CopyButton } from '@/components/copy-button';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Input } from '@/components/ui/input';

/** An access token that was just made. Only its hash is stored, so this is the one time it can be read. */
export function NewToken({ token }: { token: string }) {
    return (
        <Alert role="status">
            <AlertTitle>Copy your token now</AlertTitle>
            <AlertDescription className="grid gap-3">
                <span>This is the only time it is shown. If you lose it, revoke it and create another.</span>
                <div className="flex flex-wrap gap-2">
                    <Input
                        readOnly
                        value={token}
                        aria-label="New access token"
                        className="min-w-0 flex-1 font-mono text-[13px]"
                        onFocus={(e) => e.target.select()}
                    />
                    <CopyButton text={token} label="Copy token" />
                </div>
            </AlertDescription>
        </Alert>
    );
}
