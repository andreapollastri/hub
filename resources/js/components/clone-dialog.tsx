import { CopyButton } from '@/components/copy-button';
import InputError from '@/components/input-error';
import { NewToken } from '@/components/new-token';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { urls } from '@/lib/hub';
import { type SharedData } from '@/types';
import { type RepositoryInfo } from '@/types/hub';
import { Link, useForm, usePage } from '@inertiajs/react';
import { Copy } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';

type Way = 'https' | 'ssh';

const linkStyle = 'text-foreground font-medium underline underline-offset-4';

function Step({ number, title, children }: { number: number; title: string; children: ReactNode }) {
    return (
        <li className="grid grid-cols-[1.5rem_minmax(0,1fr)] gap-x-3">
            <span aria-hidden="true" className="bg-muted flex size-6 items-center justify-center rounded-full text-xs font-medium">
                {number}
            </span>
            <div className="grid gap-2 text-sm">
                <p className="leading-6 font-medium">{title}</p>
                {children}
            </div>
        </li>
    );
}

function Command({ code, label }: { code: string; label: string }) {
    return (
        <div className="flex gap-2">
            <Input readOnly value={code} aria-label={label} className="min-w-0 flex-1 font-mono text-[13px]" onFocus={(e) => e.target.select()} />
            <CopyButton text={code} />
        </div>
    );
}

// Hub may ask for the password before it makes a token. This opens the dialog again on the way back.
const REOPEN = 'hub.clone';

/** A token for this computer, made here: nobody has to leave the page half way through a clone. */
function TokenStep() {
    const { new_token } = usePage<SharedData>().props;
    const form = useForm({ name: 'Git on my computer', access: 'git', expires_in: 365 });

    const create = () => {
        sessionStorage.setItem(REOPEN, window.location.pathname);
        form.post(urls.tokens(), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => page.props.new_token && sessionStorage.removeItem(REOPEN),
        });
    };

    if (new_token) {
        return <NewToken token={new_token} />;
    }

    return (
        <div className="grid gap-2">
            <div className="flex flex-wrap items-center gap-2">
                <Button type="button" variant="outline" disabled={form.processing} onClick={create}>
                    Create a token for this computer
                </Button>
                <Link href={urls.tokens()} className={linkStyle}>
                    Your tokens
                </Link>
            </div>
            <p className="text-muted-foreground">It opens Git only and lasts a year. You can revoke it at any moment.</p>
            <InputError message={form.errors.name} />
        </div>
    );
}

function Https({ repository }: { repository: RepositoryInfo }) {
    const { auth } = usePage<SharedData>().props;

    return (
        <ol className="grid gap-5">
            <Step number={1} title="Get an access token">
                <p className="text-muted-foreground">
                    Git signs in with a token. <strong className="text-foreground font-medium">The password of your account does not work.</strong> Do
                    you have a token on this computer already? Go to step 2.
                </p>
                <TokenStep />
            </Step>
            <Step number={2} title="Clone">
                <Command code={`git clone ${repository.clone_url}`} label="Clone command, over HTTPS" />
            </Step>
            <Step number={3} title="Answer Git, the first time">
                <dl className="bg-muted/50 grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1 rounded-md border p-3 font-mono text-[13px]">
                    <dt className="text-muted-foreground">Username:</dt>
                    <dd className="break-all">{auth.user.email}</dd>
                    <dt className="text-muted-foreground">Password:</dt>
                    <dd>the token, hub_pat_…</dd>
                </dl>
                <p className="text-muted-foreground">
                    macOS and Windows then remember it. On Linux, ask Git to:{' '}
                    <code className="text-foreground font-mono text-[13px]">git config --global credential.helper store</code>
                </p>
            </Step>
        </ol>
    );
}

function Ssh({ repository }: { repository: RepositoryInfo & { ssh_url: string } }) {
    const { has_ssh_keys } = usePage<SharedData>().props;

    return (
        <ol className="grid gap-5">
            <Step number={1} title={has_ssh_keys ? 'Your key' : 'Add your SSH key'}>
                <p className="text-muted-foreground">
                    {has_ssh_keys
                        ? 'You have added a key already. If it is of another computer, add the one of this computer too.'
                        : 'Once: Hub then knows this computer, and Git asks for no password.'}{' '}
                    <Link href={urls.sshKeys()} className={linkStyle}>
                        {has_ssh_keys ? 'Your SSH keys' : 'Add a key'}
                    </Link>
                </p>
            </Step>
            <Step number={2} title="Clone">
                <Command code={`git clone ${repository.ssh_url}`} label="Clone command, over SSH" />
            </Step>
        </ol>
    );
}

/** How to get a repository on a computer, for somebody who does it for the first time too. */
export function CloneDialog({ repository }: { repository: RepositoryInfo }) {
    const { has_ssh_keys } = usePage<SharedData>().props;
    const [open, setOpen] = useState(() => sessionStorage.getItem(REOPEN) === window.location.pathname);
    const [way, setWay] = useState<Way>(repository.ssh_url && has_ssh_keys && !open ? 'ssh' : 'https');

    useEffect(() => sessionStorage.removeItem(REOPEN), []);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline">
                    <Copy />
                    Clone
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Clone {repository.name}</DialogTitle>
                    <DialogDescription>
                        {repository.ssh_url
                            ? 'Two ways to the same repository. SSH asks for nothing once your key is added; HTTPS passes where a network blocks SSH.'
                            : 'Git signs in with an access token.'}
                    </DialogDescription>
                </DialogHeader>
                {repository.ssh_url && (
                    <ToggleGroup
                        type="single"
                        variant="outline"
                        value={way}
                        onValueChange={(value) => value && setWay(value as Way)}
                        aria-label="How to clone"
                        className="justify-start"
                    >
                        <ToggleGroupItem value="https" className="px-4">
                            HTTPS
                        </ToggleGroupItem>
                        <ToggleGroupItem value="ssh" className="px-4">
                            SSH
                        </ToggleGroupItem>
                    </ToggleGroup>
                )}
                {way === 'ssh' && repository.ssh_url ? (
                    <Ssh repository={{ ...repository, ssh_url: repository.ssh_url }} />
                ) : (
                    <Https repository={repository} />
                )}
            </DialogContent>
        </Dialog>
    );
}
