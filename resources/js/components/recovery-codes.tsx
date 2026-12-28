import { CopyButton } from '@/components/copy-button';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';

/** The codes for the day the phone is lost. Only their hashes are stored, so this is the one time they can be read. */
export function RecoveryCodes({ codes }: { codes: string[] }) {
    const text = codes.join('\n');

    return (
        <Alert role="status">
            <AlertTitle>Save your recovery codes now</AlertTitle>
            <AlertDescription className="grid gap-3">
                <span>
                    This is the only time they are shown. If you lose your phone, one of these opens your account in its place. Each one works once:
                    keep them in your password manager, or on paper.
                </span>
                <ol className="bg-muted/50 text-foreground grid gap-x-6 gap-y-1 rounded-md border p-3 font-mono text-[13px] sm:grid-cols-2">
                    {codes.map((code) => (
                        <li key={code}>{code}</li>
                    ))}
                </ol>
                <div className="flex flex-wrap gap-2">
                    <CopyButton text={text} label="Copy the codes" />
                    <Button variant="outline" asChild>
                        <a href={`data:text/plain;charset=utf-8,${encodeURIComponent(text + '\n')}`} download="hub-recovery-codes.txt">
                            Download
                        </a>
                    </Button>
                </div>
            </AlertDescription>
        </Alert>
    );
}
