import { CopyButton } from '@/components/copy-button';
import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { formatDate, timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { type SshKeyInfo } from '@/types/hub';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { type FormEventHandler } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'SSH keys', href: urls.sshKeys() }];

interface Props {
    enabled: boolean;
    login: string;
    port: number;
    host_fingerprints: { type: string; fingerprint: string }[];
    keys: SshKeyInfo[];
}

function Command({ title, code }: { title: string; code: string }) {
    return (
        <div className="grid gap-2">
            <p className="text-sm">{title}</p>
            <div className="flex gap-2">
                <Input readOnly value={code} aria-label={title} className="min-w-0 flex-1 font-mono text-[13px]" onFocus={(e) => e.target.select()} />
                <CopyButton text={code} />
            </div>
        </div>
    );
}

export default function SshKeys({ enabled, login, port, host_fingerprints, keys }: Props) {
    const { auth } = usePage<SharedData>().props;
    const form = useForm({ name: '', key: '' });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(urls.sshKeys(), { preserveScroll: true, onSuccess: () => form.reset() });
    };

    const remove = (key: SshKeyInfo) => {
        if (window.confirm(`Delete ${key.name}? The computer that has this key can no longer clone or push over SSH.`)) {
            router.delete(`${urls.sshKeys()}/${key.id}`, { preserveScroll: true });
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="SSH keys" />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall
                        title="SSH keys"
                        description="A key is a pair of files on your computer. Give Hub the public one, and Git signs in by itself: no user name, no password."
                    />

                    {!enabled && (
                        <Alert>
                            <AlertTitle>This Hub does not answer over SSH yet</AlertTitle>
                            <AlertDescription>
                                Whoever looks after the server turns it on with{' '}
                                <code className="font-mono text-[13px]">sudo hub-admin ssh enable</code>. Until then, clone over HTTPS with an access
                                token.
                            </AlertDescription>
                        </Alert>
                    )}

                    <div className="grid gap-4 rounded-md border p-4">
                        <Command title="1. Print the public key of this computer" code="cat ~/.ssh/id_ed25519.pub" />
                        <Command title="No such file? Create the pair first, then print it" code={`ssh-keygen -t ed25519 -C "${auth.user.email}"`} />
                        <p className="text-sm">2. Paste the line below and add it.</p>
                        <Command title="3. Try it: Hub answers with your name" code={`ssh -T ${port === 22 ? '' : `-p ${port} `}${login}`} />
                    </div>

                    <form onSubmit={submit} className="space-y-6">
                        <div className="grid gap-2">
                            <Label htmlFor="ssh-key">Public key</Label>
                            <Textarea
                                id="ssh-key"
                                value={form.data.key}
                                onChange={(e) => form.setData('key', e.target.value)}
                                placeholder="ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAA… you@laptop"
                                rows={4}
                                className="font-mono text-[13px] break-all"
                                autoComplete="off"
                                spellCheck={false}
                                required
                            />
                            <InputError message={form.errors.key} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="ssh-key-name">Name</Label>
                            <Input
                                id="ssh-key-name"
                                value={form.data.name}
                                onChange={(e) => form.setData('name', e.target.value)}
                                placeholder="Which computer it is. Empty: the end of the line you pasted"
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <Button disabled={form.processing}>Add key</Button>
                    </form>

                    <div className="space-y-3">
                        <HeadingSmall title="Your keys" description="Each one lets a computer do with Git what you can do" />
                        {keys.length === 0 ? (
                            <p className="text-muted-foreground text-sm">You have no SSH keys.</p>
                        ) : (
                            <ul className="divide-y rounded-md border">
                                {keys.map((key) => (
                                    <li key={key.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3">
                                        <div className="min-w-0 flex-1">
                                            <p className="text-sm font-medium">{key.name}</p>
                                            <p className="text-muted-foreground font-mono text-xs break-all">
                                                {key.type} {key.fingerprint}
                                            </p>
                                            <p className="text-muted-foreground text-xs">
                                                Added {formatDate(key.created_at)} ·{' '}
                                                {key.last_used_at ? `Last used ${timeAgo(key.last_used_at)}` : 'Never used'}
                                            </p>
                                        </div>
                                        <Button type="button" variant="outline" size="sm" onClick={() => remove(key)}>
                                            Delete
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>

                    {host_fingerprints.length > 0 && (
                        <div className="space-y-3">
                            <HeadingSmall
                                title="The fingerprints of this Hub"
                                description="The first time, SSH asks whether you trust the server. Say yes only if it shows one of these"
                            />
                            <ul className="grid gap-1 font-mono text-xs break-all">
                                {host_fingerprints.map((key) => (
                                    <li key={key.fingerprint}>
                                        {key.type} {key.fingerprint}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
