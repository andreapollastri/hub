import { ActiveRuns, CopyLine, kindOf, momentOf, RunStatus } from '@/components/backups';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import AppLayout from '@/layouts/app-layout';
import { formatBytes, formatDateTime, formatDuration, timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type BackupDestinationInfo, type BackupRunInfo } from '@/types/hub';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Download, Ellipsis, Plus } from 'lucide-react';
import { type FormEventHandler, type HTMLInputTypeAttribute, type ReactNode, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Backups', href: urls.backups() }];

interface Settings {
    daily: number;
    weekly: number;
    monthly: number;
    mirrors: boolean;
}

interface Props {
    destinations: BackupDestinationInfo[];
    runs: BackupRunInfo[];
    settings: Settings;
    sheet: 'never' | 'old' | 'saved';
    ssh_key: string;
    nightly: boolean;
}

export default function Backups({ destinations, runs, settings, sheet, ssh_key, nightly }: Props) {
    const { errors } = usePage().props;
    // null: closed; 'new': an empty form
    const [editing, setEditing] = useState<BackupDestinationInfo | 'new' | null>(null);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Backups" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Backups</h1>
                        <p className="text-muted-foreground max-w-2xl text-sm">
                            Encrypted copies on other servers: one zip for each repository, and one with the projects, the people and the database.
                            {nightly && ' Every night at 03:17, server time.'}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" size="sm" onClick={() => setEditing('new')}>
                            <Plus aria-hidden />
                            Add destination
                        </Button>
                        {destinations.some((destination) => destination.enabled) && (
                            <Button size="sm" onClick={() => router.post(urls.backups(), {}, { preserveScroll: true })}>
                                Back up now
                            </Button>
                        )}
                    </div>
                </div>

                {errors.backups && (
                    <Alert variant="destructive">
                        <AlertTitle>That did not work</AlertTitle>
                        <AlertDescription>{errors.backups}</AlertDescription>
                    </Alert>
                )}

                {!nightly && (
                    <Alert>
                        <AlertTitle>Nothing starts these backups at night</AlertTitle>
                        <AlertDescription>
                            This Hub was set up by hand. Run <code className="font-mono text-[13px]">php artisan hub:backup --night</code> once a day,
                            from cron.
                        </AlertDescription>
                    </Alert>
                )}

                {destinations.length > 0 && sheet !== 'saved' && <SheetWarning old={sheet === 'old'} />}

                <ActiveRuns runs={runs} />

                {destinations.length === 0 ? (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">No backup leaves this server yet</CardTitle>
                            <CardDescription>
                                Add an S3 bucket or an SFTP server. If this server is lost, everything comes back from there with one command. A
                                single repository comes back from this page.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <Button size="sm" onClick={() => setEditing('new')}>
                                <Plus aria-hidden />
                                Add destination
                            </Button>
                        </CardContent>
                    </Card>
                ) : (
                    <div className="grid gap-4 lg:grid-cols-2">
                        {destinations.map((destination) => (
                            <Destination key={destination.id} destination={destination} onEdit={() => setEditing(destination)} />
                        ))}
                    </div>
                )}

                <div className="grid items-start gap-4 lg:grid-cols-2">
                    <Keep settings={settings} />
                    {destinations.length > 0 && <Recovery />}
                </div>

                {runs.length > 0 && <History runs={runs} />}
            </div>

            <Dialog open={editing !== null} onOpenChange={(open) => !open && setEditing(null)}>
                {editing !== null && (
                    <DestinationForm
                        key={editing === 'new' ? 'new' : editing.id}
                        destination={editing === 'new' ? null : editing}
                        sshKey={ssh_key}
                        onDone={() => setEditing(null)}
                    />
                )}
            </Dialog>
        </AppLayout>
    );
}

/** A plain link: the browser saves a file, and asks for the password first when it is time to. */
function SheetButton({ variant }: { variant?: 'outline' }) {
    return (
        <Button size="sm" variant={variant} asChild>
            <a href={`${urls.backups()}/recovery-sheet`} onClick={() => setTimeout(() => router.reload({ only: ['sheet'] }), 1500)}>
                <Download aria-hidden />
                Download the recovery sheet
            </a>
        </Button>
    );
}

function SheetWarning({ old }: { old: boolean }) {
    return (
        <Alert variant="destructive">
            <AlertTitle>{old ? 'The recovery sheet you have is out of date' : 'Without the recovery sheet nobody can open these backups'}</AlertTitle>
            <AlertDescription className="grid justify-items-start gap-3">
                <p>
                    {old
                        ? 'The destinations changed since it was downloaded. Replace it with a new one.'
                        : 'The backups are locked with a key that is only on this server. Download the sheet and keep it somewhere else, in a password manager for example.'}
                </p>
                <SheetButton variant="outline" />
            </AlertDescription>
        </Alert>
    );
}

function state(destination: BackupDestinationInfo): { label: string; variant: 'secondary' | 'destructive' | 'outline' } {
    if (!destination.enabled) {
        return { label: 'Paused', variant: 'outline' };
    }

    if (destination.failing_since) {
        return { label: 'Failing', variant: 'destructive' };
    }

    if (destination.late) {
        return { label: 'Late', variant: 'destructive' };
    }

    return destination.last_ok_at ? { label: 'Working', variant: 'secondary' } : { label: 'No backup yet', variant: 'outline' };
}

function Destination({ destination, onEdit }: { destination: BackupDestinationInfo; onEdit: () => void }) {
    const url = urls.backupDestination(destination.id);
    const { label, variant } = state(destination);

    const remove = () => {
        if (window.confirm(`Remove ${destination.name}? Hub sends nothing there any more. The backups that are there stay there.`)) {
            router.delete(url, { preserveScroll: true });
        }
    };

    return (
        <Card className="min-w-0">
            <CardHeader>
                <CardDescription>{destination.driver === 's3' ? 'S3' : 'SFTP'}</CardDescription>
                <CardTitle className="flex flex-wrap items-center gap-2 text-xl">
                    {destination.name}
                    <Badge variant={variant}>{label}</Badge>
                </CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4 text-sm">
                <dl className="text-muted-foreground grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1">
                    <dt>Place</dt>
                    <dd className="text-foreground font-mono text-[13px] break-all">{destination.place}</dd>
                    <dt>Last backup</dt>
                    <dd className="text-foreground">{timeAgo(destination.last_ok_at)}</dd>
                    <dt>Last test</dt>
                    <dd className="text-foreground">{timeAgo(destination.tested_at)}</dd>
                    {destination.failing_since && (
                        <>
                            <dt>Failing since</dt>
                            <dd className="text-foreground">{formatDateTime(destination.failing_since)}</dd>
                        </>
                    )}
                </dl>
                <div className="flex flex-wrap gap-2">
                    <Button size="sm" asChild>
                        <Link href={url}>Open and restore</Link>
                    </Button>
                    <Button
                        variant="outline"
                        size="sm"
                        title="Opens the last backup as a restore would, without changing anything"
                        disabled={!destination.last_ok_at}
                        onClick={() => router.post(`${url}/test`, {}, { preserveScroll: true })}
                    >
                        Test
                    </Button>
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <Button variant="outline" size="sm" aria-label={`More for ${destination.name}`}>
                                <Ellipsis aria-hidden />
                            </Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="start">
                            <DropdownMenuItem onSelect={() => router.post(urls.backups(), { destination: destination.id }, { preserveScroll: true })}>
                                Back up only here
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={onEdit}>Edit</DropdownMenuItem>
                            <DropdownMenuItem
                                onSelect={() => router.put(`${url}/enabled`, { enabled: !destination.enabled }, { preserveScroll: true })}
                            >
                                {destination.enabled ? 'Pause' : 'Resume'}
                            </DropdownMenuItem>
                            <DropdownMenuItem onSelect={remove}>Remove</DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>
            </CardContent>
        </Card>
    );
}

function Keep({ settings }: { settings: Settings }) {
    const form = useForm({ ...settings });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.put(`${urls.backups()}/settings`, { preserveScroll: true, onSuccess: () => form.setDefaults() });
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">What is kept</CardTitle>
                <CardDescription>
                    Older backups are deleted, with the zips no other backup needs. A repository that does not change is sent once, however many
                    backups it is in.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} className="grid gap-4">
                    <div className="grid grid-cols-3 gap-4">
                        {(['daily', 'weekly', 'monthly'] as const).map((name) => (
                            <Field
                                key={name}
                                id={`keep-${name}`}
                                label={{ daily: 'Days', weekly: 'Weeks', monthly: 'Months' }[name]}
                                error={form.errors[name]}
                            >
                                <Input
                                    id={`keep-${name}`}
                                    type="number"
                                    min={name === 'daily' ? 1 : 0}
                                    max={{ daily: 365, weekly: 104, monthly: 120 }[name]}
                                    value={form.data[name]}
                                    onChange={(e) => form.setData(name, Number(e.target.value))}
                                    required
                                />
                            </Field>
                        ))}
                    </div>
                    <div className="flex items-start gap-3">
                        <Checkbox
                            id="keep-mirrors"
                            className="mt-0.5"
                            checked={form.data.mirrors}
                            onCheckedChange={(checked) => form.setData('mirrors', checked === true)}
                        />
                        <div className="grid gap-1">
                            <Label htmlFor="keep-mirrors">Mirrored packages too</Label>
                            <p className="text-muted-foreground text-sm">
                                Private packages are always saved. The mirrored ones can be downloaded again from the public registries, as long as
                                they are there.
                            </p>
                        </div>
                    </div>
                    <div>
                        <Button size="sm" variant="outline" disabled={form.processing || !form.isDirty}>
                            Save
                        </Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    );
}

function Recovery() {
    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">If this server is lost</CardTitle>
                <CardDescription>
                    Install Hub on a new server, copy the recovery sheet to it and run this command. Projects, people, repositories, packages and
                    settings come back.
                </CardDescription>
            </CardHeader>
            <CardContent className="grid justify-items-stretch gap-4">
                <CopyLine title="On the new server" text="sudo hub-admin restore offsite hub-recovery.json" />
                <p className="text-muted-foreground text-sm">
                    The sheet holds the key of the backups and how to sign in at the destinations. Whoever has it can read everything: keep it like a
                    password.
                </p>
                <div>
                    <SheetButton variant="outline" />
                </div>
            </CardContent>
        </Card>
    );
}

function History({ runs }: { runs: BackupRunInfo[] }) {
    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">History</CardTitle>
            </CardHeader>
            <CardContent>
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>When</TableHead>
                            <TableHead>What</TableHead>
                            <TableHead>Result</TableHead>
                            <TableHead className="text-right">Size</TableHead>
                            <TableHead className="text-right">Sent</TableHead>
                            <TableHead className="text-right">Took</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {runs.map((run) => (
                            <TableRow key={run.id} className="align-top">
                                <TableCell className="whitespace-nowrap" title={run.at ? formatDateTime(run.at) : undefined}>
                                    {timeAgo(run.at)}
                                </TableCell>
                                <TableCell className="whitespace-nowrap">
                                    {kindOf(run)}, {run.destination}
                                    <span className="text-muted-foreground block text-xs">{run.user ? `Asked by ${run.user}` : 'By itself'}</span>
                                </TableCell>
                                <TableCell className="min-w-64">
                                    <RunStatus run={run} />
                                    {run.message && run.status !== 'running' && (
                                        <span className="text-muted-foreground mt-1 block text-xs break-words whitespace-pre-line">
                                            {run.message}
                                        </span>
                                    )}
                                    {run.kind === 'backup' && run.snapshot && (run.status === 'ok' || run.status === 'warning') && (
                                        <Link
                                            href={`${urls.backupDestination(run.destination_id)}?snapshot=${run.snapshot}`}
                                            className="mt-1 block text-xs underline underline-offset-4"
                                        >
                                            Open the backup of {formatDateTime(momentOf(run.snapshot))}
                                        </Link>
                                    )}
                                </TableCell>
                                <TableCell className="text-right whitespace-nowrap tabular-nums">{run.size > 0 && formatBytes(run.size)}</TableCell>
                                <TableCell className="text-right whitespace-nowrap tabular-nums">
                                    {run.kind === 'backup' && run.uploaded > 0 && formatBytes(run.uploaded)}
                                </TableCell>
                                <TableCell className="text-right whitespace-nowrap tabular-nums">{formatDuration(run.seconds)}</TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </CardContent>
        </Card>
    );
}

function Field({ id, label, error, hint, children }: { id: string; label: string; error?: string; hint?: string; children: ReactNode }) {
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            {hint && <p className="text-muted-foreground text-xs">{hint}</p>}
            <InputError message={error} />
        </div>
    );
}

interface FormProps {
    destination: BackupDestinationInfo | null;
    sshKey: string;
    onDone: () => void;
}

function DestinationForm({ destination, sshKey, onDone }: FormProps) {
    const config = destination?.config ?? {};
    const text = (name: string, fallback = '') => String(config[name] ?? fallback);
    const form = useForm({
        name: destination?.name ?? '',
        driver: destination?.driver ?? 's3',
        endpoint: text('endpoint'),
        region: text('region', 'us-east-1'),
        bucket: text('bucket'),
        key: text('key'),
        secret: '',
        host: text('host'),
        port: text('port', '22'),
        username: text('username'),
        auth: text('auth', 'key'),
        password: '',
        path: text('path'),
    });
    // What the checks say about the connection, which is not about one field
    const failure = (form.errors as Record<string, string>).connection;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onDone };

        if (destination) {
            form.put(urls.backupDestination(destination.id), options);
        } else {
            form.post(`${urls.backups()}/destinations`, options);
        }
    };

    const input = (
        name: 'name' | 'endpoint' | 'region' | 'bucket' | 'key' | 'secret' | 'host' | 'port' | 'username' | 'password' | 'path',
        label: string,
        { hint, placeholder, required = true, type }: { hint?: string; placeholder?: string; required?: boolean; type?: HTMLInputTypeAttribute } = {},
    ) => (
        <Field id={`destination-${name}`} label={label} error={form.errors[name]} hint={hint}>
            <Input
                id={`destination-${name}`}
                type={type}
                value={form.data[name]}
                onChange={(e) => form.setData(name, e.target.value)}
                placeholder={placeholder}
                required={required}
                autoComplete={type === 'password' ? 'new-password' : 'off'}
                spellCheck={false}
            />
        </Field>
    );

    return (
        <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-xl">
            <DialogHeader>
                <DialogTitle>{destination ? `Edit ${destination.name}` : 'Add destination'}</DialogTitle>
                <DialogDescription>Hub writes a file there, reads it back and deletes it before it saves the destination.</DialogDescription>
            </DialogHeader>
            <form onSubmit={submit} className="grid min-w-0 gap-4">
                {!destination && (
                    <ToggleGroup
                        type="single"
                        variant="outline"
                        size="sm"
                        className="justify-start"
                        aria-label="Kind"
                        value={form.data.driver}
                        onValueChange={(driver) => driver && form.setData('driver', driver as 's3' | 'sftp')}
                    >
                        <ToggleGroupItem value="s3">S3</ToggleGroupItem>
                        <ToggleGroupItem value="sftp">SFTP</ToggleGroupItem>
                    </ToggleGroup>
                )}

                {input('name', 'Name', { placeholder: form.data.driver === 's3' ? 'Backblaze' : 'Office NAS' })}

                {form.data.driver === 's3' ? (
                    <>
                        {input('endpoint', 'Endpoint', {
                            required: false,
                            placeholder: 'https://s3.eu-central-003.backblazeb2.com',
                            hint: 'Empty for Amazon S3. The address your provider gives for Backblaze, Cloudflare R2, Hetzner, MinIO and the others.',
                        })}
                        <div className="grid gap-4 sm:grid-cols-2">
                            {input('bucket', 'Bucket')}
                            {input('region', 'Region')}
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2">
                            {input('key', 'Access key')}
                            {input('secret', 'Secret key', {
                                type: 'password',
                                required: !destination,
                                hint: destination ? 'Leave it empty to keep the one there is' : undefined,
                            })}
                        </div>
                        {input('path', 'Directory', { required: false, placeholder: 'hub', hint: 'Empty: the top of the bucket' })}
                    </>
                ) : (
                    <>
                        <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_6rem]">
                            {input('host', 'Host', { placeholder: 'backup.example.com' })}
                            {input('port', 'Port', { type: 'number' })}
                        </div>
                        <div className="grid gap-4 sm:grid-cols-2">
                            {input('username', 'User name')}
                            {input('path', 'Directory', { placeholder: 'backups/hub' })}
                        </div>
                        <Field id="destination-auth" label="Signs in with">
                            <ToggleGroup
                                id="destination-auth"
                                type="single"
                                variant="outline"
                                size="sm"
                                className="justify-start"
                                value={form.data.auth}
                                onValueChange={(auth) => auth && form.setData('auth', auth)}
                            >
                                <ToggleGroupItem value="key">SSH key</ToggleGroupItem>
                                <ToggleGroupItem value="password">Password</ToggleGroupItem>
                            </ToggleGroup>
                        </Field>
                        {form.data.auth === 'key' ? (
                            <CopyLine title="Add the key of Hub to ~/.ssh/authorized_keys of that user, then save" text={sshKey} />
                        ) : (
                            input('password', 'Password', {
                                type: 'password',
                                required: config.auth !== 'password',
                                hint: config.auth === 'password' ? 'Leave it empty to keep the one there is' : undefined,
                            })
                        )}
                        {config.host_key && (
                            <p className="text-muted-foreground text-xs break-all">
                                The key of that server: <span className="font-mono">{config.host_key}</span>. Hub refuses to sign in if it changes,
                                until you save here again.
                            </p>
                        )}
                    </>
                )}

                {failure && (
                    <Alert variant="destructive">
                        <AlertTitle>Hub cannot use it</AlertTitle>
                        <AlertDescription className="break-words">{failure}</AlertDescription>
                    </Alert>
                )}

                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onDone}>
                        Cancel
                    </Button>
                    <Button disabled={form.processing}>{form.processing ? 'Trying it…' : 'Try it and save'}</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    );
}
