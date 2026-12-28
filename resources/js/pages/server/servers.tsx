import { CopyButton } from '@/components/copy-button';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { plural, timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type ServerInfo } from '@/types/hub';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { type FormEventHandler, useState } from 'react';

interface Props {
    servers: ServerInfo[];
    projects: { id: number; name: string }[];
    abilities: string[];
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Cipi servers', href: urls.servers() }];

export default function Servers({ servers, projects, abilities }: Props) {
    const { errors } = usePage().props;
    // null: closed; 'new': an empty form
    const [editing, setEditing] = useState<ServerInfo | 'new' | null>(null);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Cipi servers" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Cipi servers</h1>
                        <p className="text-muted-foreground max-w-2xl text-sm">
                            Where Hub sends the code. It asks through their API, with a token that can only do what a deployment needs: no SSH, and no
                            access to the server.
                        </p>
                    </div>
                    <Button size="sm" onClick={() => setEditing('new')}>
                        <Plus aria-hidden />
                        Add server
                    </Button>
                </div>

                {errors.server && (
                    <Alert variant="destructive">
                        <AlertTitle>That did not work</AlertTitle>
                        <AlertDescription>{errors.server}</AlertDescription>
                    </Alert>
                )}

                {servers.length === 0 ? (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">No server yet</CardTitle>
                            <CardDescription>
                                A server with Cipi and its API on: <span className="font-mono text-[13px]">cipi api your-address</span>. The projects
                                you open it to can deploy there.{' '}
                                <a href={urls.docs('deployments')} className="underline underline-offset-4">
                                    What to do on the server
                                </a>
                                .
                            </CardDescription>
                        </CardHeader>
                    </Card>
                ) : (
                    <div className="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
                        {servers.map((server) => (
                            <ServerCard key={server.id} server={server} onEdit={() => setEditing(server)} />
                        ))}
                    </div>
                )}
            </div>

            <Dialog open={editing !== null} onOpenChange={(open) => !open && setEditing(null)}>
                {editing !== null && (
                    <ServerForm
                        key={editing === 'new' ? 'new' : editing.id}
                        server={editing === 'new' ? null : editing}
                        projects={projects}
                        abilities={abilities}
                        onDone={() => setEditing(null)}
                    />
                )}
            </Dialog>
        </AppLayout>
    );
}

function ServerCard({ server, onEdit }: { server: ServerInfo; onEdit: () => void }) {
    const url = `${urls.servers()}/${server.id}`;

    const remove = () => {
        if (window.confirm(`Remove ${server.name}? What runs there keeps running. Hub forgets the token, and deploys nothing there any more.`)) {
            router.delete(url, { preserveScroll: true });
        }
    };

    return (
        <Card className="min-w-0">
            <CardHeader>
                <CardTitle className="flex flex-wrap items-center gap-2 text-xl">
                    {server.name}
                    <Badge variant={server.error ? 'destructive' : 'secondary'}>{server.error ? 'Does not work' : 'Answers'}</Badge>
                </CardTitle>
                <CardDescription className="break-all">{server.url}</CardDescription>
            </CardHeader>
            <CardContent className="grid gap-4 text-sm">
                {server.error && <p className="text-red-600 dark:text-red-400">{server.error}</p>}
                <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1">
                    {server.version && (
                        <>
                            <dt className="text-muted-foreground">Cipi</dt>
                            <dd>{server.version}</dd>
                        </>
                    )}
                    <dt className="text-muted-foreground">Asked</dt>
                    <dd>{timeAgo(server.checked_at)}</dd>
                    <dt className="text-muted-foreground">Tells Hub</dt>
                    <dd>
                        {server.tells
                            ? `What happens there${server.heard_at === null ? '' : `, last ${timeAgo(server.heard_at)}`}`
                            : 'Nothing: Hub asks every hour'}
                    </dd>
                    <dt className="text-muted-foreground">Open to</dt>
                    <dd>
                        {server.all_projects
                            ? 'Every project'
                            : server.projects.length === 0
                              ? 'No project'
                              : server.projects.map((project) => project.name).join(', ')}
                    </dd>
                </dl>

                {server.environments.length > 0 && (
                    <div className="grid gap-2">
                        <h3 className="font-medium">{plural(server.environments.length, 'environment', 'environments')}</h3>
                        <ul className="divide-y rounded-lg border">
                            {server.environments.map((environment) => (
                                <li key={`${environment.repository}/${environment.name}`} className="grid gap-0.5 px-3 py-2">
                                    <div className="flex flex-wrap items-baseline justify-between gap-x-3">
                                        <Link
                                            href={`/projects/${environment.repository}/deployments`}
                                            className="min-w-0 truncate font-medium underline-offset-4 hover:underline"
                                        >
                                            {environment.repository} <span className="text-muted-foreground font-normal">{environment.name}</span>
                                        </Link>
                                        <span className="font-mono text-[13px]">{environment.app}</span>
                                    </div>
                                    <p className="text-muted-foreground text-xs">
                                        {environment.error ??
                                            [
                                                environment.domain,
                                                environment.php && `PHP ${environment.php}`,
                                                environment.previews !== null
                                                    ? plural(environment.previews, 'preview', 'previews')
                                                    : environment.live_at === null
                                                      ? 'nothing live yet'
                                                      : `last release ${timeAgo(environment.live_at)}`,
                                            ]
                                                .filter(Boolean)
                                                .join(', ')}
                                    </p>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                <div className="flex flex-wrap gap-2">
                    <Button size="sm" variant="outline" onClick={() => router.post(`${url}/check`, {}, { preserveScroll: true })}>
                        Ask it now
                    </Button>
                    <Button size="sm" variant="outline" onClick={onEdit}>
                        Edit
                    </Button>
                    <Button size="sm" variant="outline" onClick={remove}>
                        Remove
                    </Button>
                </div>
            </CardContent>
        </Card>
    );
}

function ServerForm({
    server,
    projects,
    abilities,
    onDone,
}: {
    server: ServerInfo | null;
    projects: Props['projects'];
    abilities: string[];
    onDone: () => void;
}) {
    const form = useForm({
        name: server?.name ?? '',
        url: server?.url ?? '',
        token: '',
        all_projects: server?.all_projects ?? false,
        projects: server?.projects.map((project) => project.id) ?? [],
    });
    const command = `cipi api token create --name=hub --abilities=${abilities.join(',')}`;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onDone };

        if (server) {
            form.put(`${urls.servers()}/${server.id}`, options);
        } else {
            form.post(urls.servers(), options);
        }
    };

    const toggle = (id: number, on: boolean) =>
        form.setData('projects', on ? [...form.data.projects, id] : form.data.projects.filter((one) => one !== id));

    return (
        <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-xl">
            <DialogHeader>
                <DialogTitle>{server ? `Edit ${server.name}` : 'Add server'}</DialogTitle>
                <DialogDescription>Hub asks it who it is before it saves.</DialogDescription>
            </DialogHeader>
            <form onSubmit={submit} className="grid min-w-0 gap-4">
                {!server && (
                    <div className="grid gap-2">
                        <Label htmlFor="name">Name</Label>
                        <Input
                            id="name"
                            value={form.data.name}
                            onChange={(event) => form.setData('name', event.target.value)}
                            placeholder="prod-01"
                            className="font-mono"
                            autoComplete="off"
                            required
                        />
                        <p className="text-muted-foreground text-xs">
                            What <span className="font-mono">.hub.yml</span> says: cipi://{form.data.name || 'prod-01'}/app. It does not change later.
                        </p>
                        <InputError message={form.errors.name} />
                    </div>
                )}
                <div className="grid gap-2">
                    <Label htmlFor="url">Address of its API</Label>
                    <Input
                        id="url"
                        value={form.data.url}
                        onChange={(event) => form.setData('url', event.target.value)}
                        placeholder="https://cipi.example.com"
                        autoComplete="off"
                        required
                    />
                    <InputError message={form.errors.url} />
                </div>
                <div className="grid min-w-0 gap-2">
                    <Label htmlFor="token">Token</Label>
                    <Input
                        id="token"
                        type="password"
                        value={form.data.token}
                        onChange={(event) => form.setData('token', event.target.value)}
                        autoComplete="new-password"
                        required={!server}
                    />
                    <InputError message={form.errors.token} />
                    <p className="text-muted-foreground text-xs">
                        {server ? 'Empty keeps the one there is. A new one comes from this, on the server:' : 'It comes from this, on the server:'}
                    </p>
                    <div className="bg-muted flex items-start gap-2 rounded-md p-2">
                        <code className="min-w-0 flex-1 font-mono text-xs break-all">{command}</code>
                        <CopyButton text={command} />
                    </div>
                </div>
                <fieldset className="grid gap-3">
                    <legend className="text-sm font-medium">Who deploys there</legend>
                    <Label className="flex items-center gap-2 font-normal">
                        <Checkbox checked={form.data.all_projects} onCheckedChange={(checked) => form.setData('all_projects', checked === true)} />
                        Every project, the ones to come too
                    </Label>
                    {!form.data.all_projects && (
                        <div className="grid max-h-48 gap-2 overflow-y-auto rounded-md border p-3 sm:grid-cols-2">
                            {projects.length === 0 && <p className="text-muted-foreground text-sm">There is no project yet.</p>}
                            {projects.map((project) => (
                                <Label key={project.id} className="flex items-center gap-2 font-normal">
                                    <Checkbox
                                        checked={form.data.projects.includes(project.id)}
                                        onCheckedChange={(checked) => toggle(project.id, checked === true)}
                                    />
                                    {project.name}
                                </Label>
                            ))}
                        </div>
                    )}
                    <InputError message={form.errors.projects} />
                </fieldset>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onDone}>
                        Cancel
                    </Button>
                    <Button disabled={form.processing}>{form.processing ? 'Asking it…' : 'Save'}</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    );
}
