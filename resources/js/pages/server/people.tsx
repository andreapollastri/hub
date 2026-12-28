import InputError from '@/components/input-error';
import { RoleSelect } from '@/components/role-select';
import { SecretLink } from '@/components/secret-link';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { formatDate, plural, timeAgo, urls } from '@/lib/hub';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { type Membership, type Option, type PersonSummary } from '@/types/hub';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ShieldCheck, UserPlus } from 'lucide-react';
import { useState, type FormEventHandler } from 'react';

interface ProjectRow {
    name: string;
    slug: string;
    stack: string;
    repositories_count: number;
    members_count: number;
    pushed_at: number | null;
}

interface InvitationRow {
    id: number;
    email: string;
    name: string | null;
    by: string | null;
    expires_at: number;
    expired: boolean;
    projects: Membership[];
}

type Rules = {
    registration: boolean;
    invitations: string;
    projects: string;
};

interface Props {
    people: (PersonSummary & { projects: Membership[] })[];
    projects: ProjectRow[];
    invitations: InvitationRow[];
    settings: Rules;
    roles: Option[];
    mail: boolean;
    /** The names of the providers of single sign-on, by slug. */
    providers: Record<string, string>;
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'People', href: urls.people() }];
const TABS = ['People', 'Access', 'Projects', 'Who can come in'] as const;

export default function People({ people, projects, invitations, settings, roles, mail, providers }: Props) {
    const { url } = usePage();
    const asked = TABS.find((tab) => url.endsWith(`tab=${encodeURIComponent(tab.toLowerCase())}`));
    const [tab, setTab] = useState<(typeof TABS)[number]>(asked ?? 'People');
    const [filter, setFilter] = useState('');
    const problems = usePage().props.errors as Record<string, string>;
    const wanted = filter.trim().toLowerCase();
    const shown = people.filter((person) =>
        `${person.name} ${person.email} ${person.projects.map((project) => project.name).join(' ')}`.toLowerCase().includes(wanted),
    );
    const labelOf = (role: string) => roles.find((option) => option.value === role)?.label ?? role;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="People" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">People</h1>
                        <p className="text-muted-foreground max-w-3xl text-sm">
                            Who has an account on this Hub, and which projects they reach. An administrator looks after all of it, and reads only the
                            code of the projects they are in.
                        </p>
                    </div>
                    <InviteDialog projects={projects} roles={roles} />
                </div>

                <SecretLink />

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div role="tablist" aria-label="People" className="bg-muted flex flex-wrap rounded-md p-1">
                        {TABS.map((title) => (
                            <button
                                key={title}
                                type="button"
                                role="tab"
                                aria-selected={tab === title}
                                onClick={() => setTab(title)}
                                className={cn(
                                    'rounded-sm px-3 py-1 text-sm',
                                    tab === title ? 'bg-background font-medium shadow-xs' : 'text-muted-foreground',
                                )}
                            >
                                {title}
                            </button>
                        ))}
                    </div>
                    {(tab === 'People' || tab === 'Access') && (
                        <Input
                            value={filter}
                            onChange={(e) => setFilter(e.target.value)}
                            placeholder="Name, address or project"
                            aria-label="Filter people"
                            className="w-full sm:w-64"
                        />
                    )}
                </div>

                <InputError message={problems.member ?? problems.role} />

                {tab === 'People' && (
                    <>
                        <Card className="overflow-hidden">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Person</TableHead>
                                        <TableHead>Projects</TableHead>
                                        <TableHead>Sign-in</TableHead>
                                        <TableHead className="text-right">Last here</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {shown.map((person) => (
                                        <TableRow key={person.id} className={cn(person.suspended_at && 'opacity-60')}>
                                            <TableCell>
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <Link href={urls.person(person.id)} className="font-medium underline-offset-4 hover:underline">
                                                        {person.name}
                                                    </Link>
                                                    {person.admin && <Badge>Administrator</Badge>}
                                                    {person.suspended_at && <Badge variant="destructive">Suspended</Badge>}
                                                </div>
                                                <p className="text-muted-foreground text-xs">{person.email}</p>
                                            </TableCell>
                                            <TableCell>
                                                {person.projects.length === 0 ? (
                                                    <span className="text-muted-foreground text-sm">None</span>
                                                ) : (
                                                    <div className="flex max-w-md flex-wrap gap-1.5">
                                                        {person.projects.map((project) => (
                                                            <Badge key={project.slug} variant="secondary" className="font-normal">
                                                                {project.name}
                                                                <span className="text-muted-foreground ml-1">
                                                                    {labelOf(project.role).toLowerCase()}
                                                                </span>
                                                            </Badge>
                                                        ))}
                                                    </div>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-sm whitespace-nowrap">{signIn(person, providers)}</TableCell>
                                            <TableCell className="text-muted-foreground text-right text-sm whitespace-nowrap">
                                                {timeAgo(person.last_active_at)}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </Card>

                        {invitations.length > 0 && (
                            <Card>
                                <CardHeader>
                                    <CardTitle className="text-base">Invited</CardTitle>
                                    <CardDescription>
                                        {plural(invitations.length, 'person has', 'people have')} a link and no account yet.
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <ul className="divide-y">
                                        {invitations.map((invitation) => (
                                            <li key={invitation.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 first:pt-0 last:pb-0">
                                                <div className="min-w-48 flex-1">
                                                    <p className="text-sm font-medium">
                                                        {invitation.name ? `${invitation.name} · ` : ''}
                                                        {invitation.email}
                                                    </p>
                                                    <p className="text-muted-foreground text-xs">
                                                        {[
                                                            invitation.by && `Invited by ${invitation.by}`,
                                                            invitation.projects.map((project) => `${project.name} (${project.role})`).join(', ') ||
                                                                'no project',
                                                            invitation.expired
                                                                ? 'the link has expired'
                                                                : `until ${formatDate(invitation.expires_at)}`,
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' · ')}
                                                    </p>
                                                </div>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => router.post(`/people/invitations/${invitation.id}`, {}, { preserveScroll: true })}
                                                >
                                                    New link
                                                </Button>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => router.delete(`/people/invitations/${invitation.id}`, { preserveScroll: true })}
                                                >
                                                    Withdraw
                                                </Button>
                                            </li>
                                        ))}
                                    </ul>
                                </CardContent>
                            </Card>
                        )}
                    </>
                )}

                {tab === 'Access' && <AccessTable people={shown} projects={projects} roles={roles} />}

                {tab === 'Projects' && (
                    <Card className="overflow-hidden">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Project</TableHead>
                                    <TableHead>Repositories</TableHead>
                                    <TableHead>Members</TableHead>
                                    <TableHead>Last push</TableHead>
                                    <TableHead />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {projects.map((project) => (
                                    <TableRow key={project.slug}>
                                        <TableCell>
                                            <p className="font-medium">{project.name}</p>
                                            <p className="text-muted-foreground text-xs">{project.stack}</p>
                                        </TableCell>
                                        <TableCell>{project.repositories_count}</TableCell>
                                        <TableCell className={cn(project.members_count === 0 && 'text-destructive')}>
                                            {project.members_count === 0 ? 'Nobody' : project.members_count}
                                        </TableCell>
                                        <TableCell className="text-muted-foreground">{timeAgo(project.pushed_at)}</TableCell>
                                        <TableCell>
                                            <div className="flex justify-end gap-2">
                                                <Button variant="outline" size="sm" asChild>
                                                    <Link href={urls.members(project.slug)}>Members</Link>
                                                </Button>
                                                <Button variant="outline" size="sm" asChild>
                                                    <Link href={urls.projectSettings(project.slug)}>Settings</Link>
                                                </Button>
                                            </div>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </Card>
                )}

                {tab === 'Who can come in' && <RulesForm settings={settings} mail={mail} />}
            </div>
        </AppLayout>
    );
}

function signIn(person: PersonSummary, providers: Props['providers']) {
    const more = [
        ...person.sign_on.map((slug) => providers[slug] ?? slug),
        person.two_factor && 'second factor',
        person.passkeys && 'passkey',
    ].filter(Boolean);

    return more.length === 0 ? (
        <span className="text-muted-foreground">Password only</span>
    ) : (
        <span className="flex items-center gap-1.5">
            <ShieldCheck className="size-4 text-emerald-600 dark:text-emerald-400" />
            {more.join(', ').replace(/^./, (letter) => letter.toUpperCase())}
        </span>
    );
}

/** Everybody against every project: the role where they meet, to be changed on the spot. */
function AccessTable({ people, projects, roles }: { people: Props['people']; projects: ProjectRow[]; roles: Option[] }) {
    if (projects.length === 0) {
        return <p className="text-muted-foreground text-sm">There are no projects yet.</p>;
    }

    return (
        <div className="overflow-x-auto rounded-xl border">
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b">
                        <th className="bg-background sticky left-0 z-10 px-4 py-3 text-left font-medium">Person</th>
                        {projects.map((project) => (
                            <th key={project.slug} className="px-2 py-3 text-left font-medium whitespace-nowrap">
                                {project.name}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {people.map((person) => (
                        <tr key={person.id} className="border-b last:border-0">
                            <th scope="row" className="bg-background sticky left-0 z-10 px-4 py-2 text-left font-normal whitespace-nowrap">
                                <Link href={urls.person(person.id)} className="font-medium underline-offset-4 hover:underline">
                                    {person.name}
                                </Link>
                            </th>
                            {projects.map((project) => {
                                const role = person.projects.find((membership) => membership.slug === project.slug)?.role ?? null;

                                return (
                                    <td key={project.slug} className="px-2 py-2">
                                        <RoleSelect
                                            roles={roles}
                                            value={role}
                                            none="No access"
                                            label={`${person.name} in ${project.name}`}
                                            className={cn('h-8', role === null && 'border-dashed')}
                                            onChange={(picked) =>
                                                router.put(
                                                    `${urls.person(person.id)}/projects/${project.slug}`,
                                                    { role: picked },
                                                    { preserveScroll: true, preserveState: true },
                                                )
                                            }
                                        />
                                    </td>
                                );
                            })}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function InviteDialog({ projects, roles }: { projects: ProjectRow[]; roles: Option[] }) {
    const [open, setOpen] = useState(false);
    const form = useForm<{ email: string; name: string; projects: { slug: string; role: string }[] }>({ email: '', name: '', projects: [] });
    const roleIn = (slug: string) => form.data.projects.find((project) => project.slug === slug)?.role ?? null;

    const choose = (slug: string, role: string | null) =>
        form.setData('projects', [...form.data.projects.filter((project) => project.slug !== slug), ...(role === null ? [] : [{ slug, role }])]);

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post('/people/invitations', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setOpen(false);
            },
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button>
                    <UserPlus />
                    Add a person
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Add a person</DialogTitle>
                        <DialogDescription>
                            They get a link, choose their password and find the projects you give them. Whoever has an account already gets the
                            projects at once.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="invite-email">Email address</Label>
                        <Input
                            id="invite-email"
                            type="email"
                            value={form.data.email}
                            onChange={(e) => form.setData('email', e.target.value)}
                            placeholder="sara@example.com"
                            autoComplete="off"
                            required
                            autoFocus
                        />
                        <InputError message={form.errors.email} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="invite-name">Name</Label>
                        <Input
                            id="invite-name"
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            placeholder="Optional: they can write it themselves"
                            autoComplete="off"
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    {projects.length > 0 && (
                        <fieldset className="grid gap-2">
                            <legend className="mb-2 text-sm font-medium">Projects</legend>
                            <ul className="max-h-64 divide-y overflow-y-auto rounded-md border">
                                {projects.map((project) => (
                                    <li key={project.slug} className="flex items-center justify-between gap-3 px-3 py-2">
                                        <span className="min-w-0 truncate text-sm">{project.name}</span>
                                        <RoleSelect
                                            roles={roles}
                                            value={roleIn(project.slug)}
                                            none="No access"
                                            label={`Role in ${project.name}`}
                                            className="h-8"
                                            onChange={(role) => choose(project.slug, role)}
                                        />
                                    </li>
                                ))}
                            </ul>
                        </fieldset>
                    )}
                    <DialogFooter>
                        <Button disabled={form.processing}>Make the invitation</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function RulesForm({ settings, mail }: { settings: Rules; mail: boolean }) {
    const form = useForm<Rules>(settings);

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.put('/people/settings', { preserveScroll: true });
    };

    const choice = (name: string, checked: boolean, choose: () => void, title: string, text: string) => (
        <label className="has-checked:border-foreground flex cursor-pointer gap-3 rounded-md border p-3 text-sm">
            <input type="radio" name={name} checked={checked} onChange={choose} className="accent-foreground mt-0.5" />
            <span>
                <span className="font-medium">{title}</span>
                <span className="text-muted-foreground block text-xs">{text}</span>
            </span>
        </label>
    );

    return (
        <form onSubmit={submit} className="grid max-w-3xl gap-4">
            <Card>
                <CardHeader>
                    <CardTitle className="text-base">New accounts</CardTitle>
                    <CardDescription>
                        {mail
                            ? 'Invitations go by email, and their link is shown to whoever makes them too.'
                            : 'This Hub does not send email: the link of an invitation is shown once to whoever makes it, to hand over.'}
                    </CardDescription>
                </CardHeader>
                <CardContent className="grid gap-3">
                    {choice(
                        'registration',
                        !form.data.registration,
                        () => form.setData('registration', false),
                        'With an invitation',
                        'Nobody creates an account by themselves.',
                    )}
                    {choice(
                        'registration',
                        form.data.registration,
                        () => form.setData('registration', true),
                        'Open to anyone who reaches the sign-in page',
                        'For a Hub on a private network. A new account is in no project, and can create its own.',
                    )}
                </CardContent>
            </Card>
            {!form.data.registration && (
                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Who invites somebody new</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-3">
                        {choice(
                            'invitations',
                            form.data.invitations === 'admins',
                            () => form.setData('invitations', 'admins'),
                            'Administrators only',
                            'The owner of a project adds people who have an account.',
                        )}
                        {choice(
                            'invitations',
                            form.data.invitations === 'owners',
                            () => form.setData('invitations', 'owners'),
                            'The owners of a project too',
                            'They write an address in the members of their project, and that is enough.',
                        )}
                    </CardContent>
                </Card>
            )}
            <Card>
                <CardHeader>
                    <CardTitle className="text-base">Who creates projects</CardTitle>
                </CardHeader>
                <CardContent className="grid gap-3">
                    {choice(
                        'projects',
                        form.data.projects === 'everyone',
                        () => form.setData('projects', 'everyone'),
                        'Everybody',
                        'Whoever creates a project becomes its owner.',
                    )}
                    {choice(
                        'projects',
                        form.data.projects === 'admins',
                        () => form.setData('projects', 'admins'),
                        'Administrators only',
                        'Others work in the projects they are given.',
                    )}
                </CardContent>
            </Card>
            <div className="flex items-center gap-3">
                <Button disabled={form.processing || !form.isDirty}>Save</Button>
                {form.recentlySuccessful && <span className="text-muted-foreground text-sm">Saved</span>}
            </div>
        </form>
    );
}
