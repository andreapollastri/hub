import { ActiveRuns, CopyLine, momentOf, RunStatus } from '@/components/backups';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { formatBytes, formatDateTime, plural, timeAgo, urls } from '@/lib/hub';
import { type BackedUpRepository, type BackupDestinationInfo, type BackupRunInfo, type BackupSnapshot } from '@/types/hub';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { type FormEventHandler, useState } from 'react';

interface Props {
    destination: BackupDestinationInfo;
    snapshots: string[];
    snapshot: BackupSnapshot | null;
    error: string | null;
    projects: { id: number; name: string }[];
    runs: BackupRunInfo[];
}

export default function Backup({ destination, snapshots, snapshot, error, projects, runs }: Props) {
    const { errors } = usePage().props;
    const [restoring, setRestoring] = useState<BackedUpRepository | null>(null);
    const [search, setSearch] = useState('');
    const url = urls.backupDestination(destination.id);
    const found = (snapshot?.repositories ?? []).filter((repository) => repository.name.toLowerCase().includes(search.trim().toLowerCase()));

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Backups', href: urls.backups() },
                { title: destination.name, href: url },
            ]}
        >
            <Head title={`Backups in ${destination.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div className="min-w-0">
                        <h1 className="text-2xl font-semibold tracking-tight">{destination.name}</h1>
                        <p className="text-muted-foreground font-mono text-[13px] break-all">{destination.place}</p>
                    </div>
                    {snapshots.length > 0 && (
                        <div className="grid gap-2">
                            <Label htmlFor="snapshot">Backup of</Label>
                            <Select
                                value={snapshot?.name ?? ''}
                                onValueChange={(name) => router.get(url, { snapshot: name }, { preserveScroll: true })}
                            >
                                <SelectTrigger id="snapshot" className="w-72">
                                    <SelectValue placeholder="Choose a backup" />
                                </SelectTrigger>
                                <SelectContent>
                                    {snapshots.map((name, index) => (
                                        <SelectItem key={name} value={name}>
                                            {formatDateTime(momentOf(name))}
                                            {index === 0 ? ', the last' : ''}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    )}
                </div>

                {(error ?? errors.backups) && (
                    <Alert variant="destructive">
                        <AlertTitle>{error ? 'Hub cannot read what is there' : 'That did not work'}</AlertTitle>
                        <AlertDescription className="break-words">{error ?? errors.backups}</AlertDescription>
                    </Alert>
                )}

                <ActiveRuns runs={runs} />

                {snapshot === null
                    ? !error && (
                          <p className="text-muted-foreground text-sm">
                              There is no backup there yet. The first one is made tonight, or now from the Backups page.
                          </p>
                      )
                    : snapshot.problems.length > 0 && (
                          <Alert>
                              <AlertTitle>Something was not saved that time</AlertTitle>
                              <AlertDescription>
                                  <ul className="grid gap-1">
                                      {snapshot.problems.map((problem) => (
                                          <li key={problem}>{problem}</li>
                                      ))}
                                  </ul>
                              </AlertDescription>
                          </Alert>
                      )}

                {snapshot && (
                    <>
                        <Card>
                            <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-4 space-y-0">
                                <div className="grid gap-1.5">
                                    <CardTitle className="text-base">Repositories</CardTitle>
                                    <CardDescription>
                                        {plural(snapshot.repositories.length, 'repository', 'repositories')} and{' '}
                                        {plural(snapshot.packages, 'package', 'packages')}, {formatBytes(snapshot.size)} in all
                                    </CardDescription>
                                </div>
                                <Input
                                    type="search"
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Search"
                                    aria-label="Search the repositories"
                                    className="w-full sm:w-64"
                                />
                            </CardHeader>
                            <CardContent>
                                {found.length === 0 ? (
                                    <p className="text-muted-foreground text-sm">
                                        {snapshot.repositories.length === 0 ? 'There were no repositories.' : 'No repository has that in its name.'}
                                    </p>
                                ) : (
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>Repository</TableHead>
                                                <TableHead>Its zip</TableHead>
                                                <TableHead className="text-right">Branches</TableHead>
                                                <TableHead className="text-right">Size</TableHead>
                                                <TableHead>
                                                    <span className="sr-only">Restore</span>
                                                </TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {found.map((repository) => (
                                                <TableRow key={repository.key}>
                                                    <TableCell className="font-medium whitespace-nowrap">
                                                        {repository.name}
                                                        {repository.here === null && (
                                                            <Badge variant="outline" className="ml-2">
                                                                Not in Hub any more
                                                            </Badge>
                                                        )}
                                                        {repository.here !== null && repository.here !== repository.name && (
                                                            <span className="text-muted-foreground block text-xs font-normal">
                                                                Now {repository.here}
                                                            </span>
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-muted-foreground min-w-56 font-mono text-xs break-all">
                                                        {repository.path}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">{repository.branches}</TableCell>
                                                    <TableCell className="text-right whitespace-nowrap tabular-nums">
                                                        {formatBytes(repository.size)}
                                                    </TableCell>
                                                    <TableCell className="text-right">
                                                        <Button
                                                            size="sm"
                                                            variant="outline"
                                                            aria-label={`Restore ${repository.name}`}
                                                            onClick={() => setRestoring(repository)}
                                                        >
                                                            Restore
                                                        </Button>
                                                    </TableCell>
                                                </TableRow>
                                            ))}
                                        </TableBody>
                                    </Table>
                                )}
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">The whole Hub</CardTitle>
                                <CardDescription>
                                    It goes back to {formatDateTime(momentOf(snapshot.name))}: the projects, the people, the settings and every
                                    repository. What is there now is backed up first. On this server:
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="grid gap-4">
                                <CopyLine
                                    title="Restore everything"
                                    text={`sudo hub-admin restore offsite --snapshot ${snapshot.name} --destination ${shell(destination.name)}`}
                                />
                                <p className="text-muted-foreground text-sm">
                                    On another server, add the path of the recovery sheet after <code className="font-mono text-[13px]">offsite</code>
                                    .
                                </p>
                            </CardContent>
                        </Card>
                    </>
                )}

                {runs.some((run) => run.status !== 'queued' && run.status !== 'running') && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Last restores</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ul className="grid gap-3 text-sm">
                                {runs
                                    .filter((run) => run.status !== 'queued' && run.status !== 'running')
                                    .map((run) => (
                                        <li key={run.id} className="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                            <RunStatus run={run} />
                                            <span className="min-w-0 flex-1 break-words">{run.message}</span>
                                            <span className="text-muted-foreground text-xs">
                                                {timeAgo(run.at)}
                                                {run.user ? `, ${run.user}` : ''}
                                            </span>
                                        </li>
                                    ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}
            </div>

            <Dialog open={restoring !== null} onOpenChange={(open) => !open && setRestoring(null)}>
                {restoring && snapshot && (
                    <RestoreForm
                        key={restoring.key}
                        url={`${url}/restore`}
                        snapshot={snapshot.name}
                        repository={restoring}
                        projects={projects}
                        onDone={() => setRestoring(null)}
                    />
                )}
            </Dialog>
        </AppLayout>
    );
}

const shell = (text: string) => (/^[A-Za-z0-9._-]+$/.test(text) ? text : `'${text.replaceAll("'", `'\\''`)}'`);

interface RestoreProps {
    url: string;
    snapshot: string;
    repository: BackedUpRepository;
    projects: { id: number; name: string }[];
    onDone: () => void;
}

function RestoreForm({ url, snapshot, repository, projects, onDone }: RestoreProps) {
    const form = useForm({ snapshot, repository: repository.key, mode: 'copy', project: repository.project_id ? String(repository.project_id) : '' });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(url, { preserveScroll: true, onSuccess: onDone, onError: (errors) => errors.backups && onDone() });
    };

    const modes = [
        {
            value: 'copy',
            title: 'As a new repository',
            text: 'It is made beside whatever is there now, and nothing else changes. Look at it, then decide.',
            possible: true,
        },
        {
            value: 'replace',
            title: `Over ${repository.here ?? repository.name}`,
            text: repository.here
                ? 'Its branches and tags go back to what they were. The ones of now are kept aside inside the repository, under refs/hub. No pipeline and no webhook starts.'
                : 'Not possible: it is not in Hub any more.',
            possible: repository.here !== null && repository.branches > 0,
        },
    ];

    return (
        <DialogContent className="sm:max-w-xl">
            <DialogHeader>
                <DialogTitle>Restore {repository.name}</DialogTitle>
                <DialogDescription>As it was in the backup of {formatDateTime(momentOf(snapshot))}.</DialogDescription>
            </DialogHeader>
            <form onSubmit={submit} className="grid gap-4">
                <fieldset className="grid gap-2">
                    <legend className="sr-only">How</legend>
                    {modes.map((mode) => (
                        <label
                            key={mode.value}
                            className="has-checked:border-primary flex cursor-pointer items-start gap-3 rounded-md border p-3 has-disabled:cursor-default has-disabled:opacity-60"
                        >
                            <input
                                type="radio"
                                name="mode"
                                className="accent-primary mt-1"
                                value={mode.value}
                                checked={form.data.mode === mode.value}
                                disabled={!mode.possible}
                                onChange={() => form.setData('mode', mode.value)}
                            />
                            <span className="grid gap-1 text-sm">
                                <span className="font-medium">{mode.title}</span>
                                <span className="text-muted-foreground">{mode.text}</span>
                            </span>
                        </label>
                    ))}
                </fieldset>
                {form.data.mode === 'copy' && (
                    <div className="grid gap-2">
                        <Label htmlFor="restore-project">In the project</Label>
                        <Select value={form.data.project} onValueChange={(project) => form.setData('project', project)}>
                            <SelectTrigger id="restore-project">
                                <SelectValue placeholder="Choose a project" />
                            </SelectTrigger>
                            <SelectContent>
                                {projects.map((project) => (
                                    <SelectItem key={project.id} value={String(project.id)}>
                                        {project.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.project} />
                    </div>
                )}
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onDone}>
                        Cancel
                    </Button>
                    <Button disabled={form.processing}>Restore</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    );
}
