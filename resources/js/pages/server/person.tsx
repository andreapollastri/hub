import InputError from '@/components/input-error';
import { RoleSelect } from '@/components/role-select';
import { SecretLink } from '@/components/secret-link';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { formatDate, timeAgo, urls } from '@/lib/hub';
import { type Membership, type Option, type PersonSummary, type SignOnIdentity } from '@/types/hub';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { type FormEventHandler, type ReactNode } from 'react';

interface Door {
    name: string;
    detail: string;
    last_used_at: number | null;
}

interface Props {
    person: PersonSummary & { created_at: number | null; address_confirmed: boolean; identities: SignOnIdentity[]; tokens: Door[]; ssh_keys: Door[] };
    memberships: Membership[];
    projects: { name: string; slug: string }[];
    only_owner_of: string[];
    others: { id: number; name: string; email: string }[];
    roles: Option[];
    is_me: boolean;
    /** Whether there is a provider to sign in with. */
    sign_on: boolean;
    /** Whether a password opens Hub to them. */
    passwords: boolean;
}

export default function Person({ person, memberships, projects, only_owner_of, others, roles, is_me, sign_on, passwords }: Props) {
    const base = urls.person(person.id);
    const problems = usePage().props.errors as Record<string, string>;
    const form = useForm({ name: person.name, email: person.email });
    const adding = useForm({ project: '', role: 'developer' });
    const free = projects.filter((project) => !memberships.some((membership) => membership.slug === project.slug));

    const save: FormEventHandler = (event) => {
        event.preventDefault();
        form.put(base, { preserveScroll: true });
    };

    const add: FormEventHandler = (event) => {
        event.preventDefault();
        router.put(`${base}/projects/${adding.data.project}`, { role: adding.data.role }, { preserveScroll: true, onSuccess: () => adding.reset() });
    };

    const unconfirmed = sign_on && !person.address_confirmed;
    const waysIn = [person.password && passwords && 'A password', person.passkeys && passwords && 'a passkey', person.two_factor && 'a second factor']
        .filter(Boolean)
        .map((way, index) => (index === 0 ? String(way).replace(/^./, (letter) => letter.toUpperCase()) : String(way)));
    const ask = (question: string, run: () => void) => window.confirm(question) && run();

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'People', href: urls.people() },
                { title: person.name, href: base },
            ]}
        >
            <Head title={person.name} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div>
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-2xl font-semibold tracking-tight">{person.name}</h1>
                        {person.admin && <Badge>Administrator</Badge>}
                        {person.suspended_at && <Badge variant="destructive">Suspended</Badge>}
                        {is_me && <Badge variant="outline">You</Badge>}
                    </div>
                    <p className="text-muted-foreground text-sm">
                        {person.email} · {person.created_at ? `here since ${formatDate(person.created_at)}` : ''} · last seen{' '}
                        {timeAgo(person.last_active_at)}
                    </p>
                </div>

                <SecretLink />
                <InputError message={problems.account ?? problems.member ?? problems.role} />

                <div className="grid items-start gap-4 lg:grid-cols-2">
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Projects</CardTitle>
                            <CardDescription>What they reach, and what they can do there.</CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-4">
                            {memberships.length === 0 ? (
                                <p className="text-muted-foreground text-sm">They are in no project.</p>
                            ) : (
                                <ul className="divide-y">
                                    {memberships.map((project) => (
                                        <li key={project.slug} className="flex items-center justify-between gap-3 py-2.5 first:pt-0 last:pb-0">
                                            <span className="min-w-0 truncate text-sm font-medium">{project.name}</span>
                                            <RoleSelect
                                                roles={roles}
                                                value={project.role}
                                                none="No access"
                                                label={`Role in ${project.name}`}
                                                onChange={(role) =>
                                                    router.put(`${base}/projects/${project.slug}`, { role }, { preserveScroll: true })
                                                }
                                            />
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {free.length > 0 && (
                                <form onSubmit={add} className="flex flex-wrap gap-2 border-t pt-4">
                                    <Select value={adding.data.project} onValueChange={(project) => adding.setData('project', project)}>
                                        <SelectTrigger className="min-w-40 flex-1" aria-label="Project">
                                            <SelectValue placeholder="Add to a project" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {free.map((project) => (
                                                <SelectItem key={project.slug} value={project.slug}>
                                                    {project.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <RoleSelect
                                        roles={roles}
                                        value={adding.data.role}
                                        label="Role"
                                        onChange={(role) => adding.setData('role', role ?? 'developer')}
                                    />
                                    <Button variant="outline" disabled={adding.data.project === ''}>
                                        Add
                                    </Button>
                                </form>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Account</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={save} className="grid gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="name">Name</Label>
                                    <Input id="name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} required />
                                    <InputError message={form.errors.name} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="email">Email address</Label>
                                    <Input
                                        id="email"
                                        type="email"
                                        value={form.data.email}
                                        onChange={(e) => form.setData('email', e.target.value.toLowerCase())}
                                        required
                                    />
                                    <InputError message={form.errors.email} />
                                    {unconfirmed && (
                                        <p className="text-muted-foreground text-xs">
                                            They wrote it themselves and nobody checked it, so single sign-on does not find this account with it. Save
                                            to say that it is theirs.
                                        </p>
                                    )}
                                </div>
                                <div className="flex items-center gap-3">
                                    <Button disabled={form.processing || (!form.isDirty && !unconfirmed)}>Save</Button>
                                    {form.recentlySuccessful && <span className="text-muted-foreground text-sm">Saved</span>}
                                </div>
                            </form>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">What opens Hub in their name</CardTitle>
                            <CardDescription>{waysIn.length === 0 ? 'What is below.' : `${waysIn.join(', ')}, and what is below.`}</CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-4">
                            {person.identities.length > 0 && (
                                <ul className="divide-y border-b pb-2.5">
                                    {person.identities.map((identity) => (
                                        <li key={identity.id} className="flex items-center justify-between gap-3 py-2.5 first:pt-0">
                                            <div className="min-w-0">
                                                <p className="text-sm font-medium">{identity.name}</p>
                                                <p className="text-muted-foreground truncate text-xs">
                                                    {[identity.email, `used ${timeAgo(identity.last_login_at)}`].filter(Boolean).join(' · ')}
                                                </p>
                                            </div>
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    ask(
                                                        `Untie ${person.name} from their account of ${identity.name}? The next person who signs in there with ${person.email} gets this account.`,
                                                        () => router.delete(`${base}/sign-on/${identity.id}`, { preserveScroll: true }),
                                                    )
                                                }
                                            >
                                                Untie
                                            </Button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            {person.tokens.length + person.ssh_keys.length === 0 ? (
                                <p className="text-muted-foreground text-sm">No access tokens and no SSH keys.</p>
                            ) : (
                                <ul className="divide-y">
                                    {[...person.tokens, ...person.ssh_keys].map((door) => (
                                        <li key={`${door.name}${door.detail}`} className="py-2.5 first:pt-0 last:pb-0">
                                            <p className="text-sm font-medium">{door.name}</p>
                                            <p className="text-muted-foreground truncate text-xs">
                                                {door.detail} · used {timeAgo(door.last_used_at)}
                                            </p>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <div className="flex flex-wrap gap-2">
                                {passwords && (
                                    <Button variant="outline" onClick={() => router.post(`${base}/password-link`, {}, { preserveScroll: true })}>
                                        {person.password ? 'Link for a new password' : 'Link to choose a password'}
                                    </Button>
                                )}
                                {(person.two_factor || person.passkeys) && (
                                    <Button
                                        variant="outline"
                                        onClick={() =>
                                            ask(
                                                `Turn off the second factor of ${person.name} and delete their passkeys? Do it when they lost the phone and the recovery codes, and you are sure it is them.`,
                                                () => router.delete(`${base}/two-factor`, { preserveScroll: true }),
                                            )
                                        }
                                    >
                                        Turn off the second factor
                                    </Button>
                                )}
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        ask(
                                            `Sign ${person.name} out everywhere, and delete all their tokens and SSH keys? For a computer that was lost.`,
                                            () => router.delete(`${base}/doors`, { preserveScroll: true }),
                                        )
                                    }
                                >
                                    Close everything
                                </Button>
                            </div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">On this Hub</CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-5">
                            <Row
                                title={person.admin ? 'An administrator' : 'Not an administrator'}
                                text="Looks after people, updates, backups and the rules of the packages."
                            >
                                <Button
                                    variant="outline"
                                    onClick={() =>
                                        ask(
                                            person.admin
                                                ? `${person.name} will no longer look after this server. Go on?`
                                                : `${person.name} will look after the whole server, people and backups included. Go on?`,
                                            () => router.put(`${base}/admin`, { admin: !person.admin }, { preserveScroll: true }),
                                        )
                                    }
                                >
                                    {person.admin ? 'Take the right away' : 'Make an administrator'}
                                </Button>
                            </Row>
                            {!is_me && (
                                <Row
                                    title={person.suspended_at ? 'Suspended' : 'In use'}
                                    text="A suspended account opens nothing, neither with its tokens nor with its keys, and everything of it stays."
                                >
                                    <Button
                                        variant="outline"
                                        onClick={() => router.put(`${base}/suspended`, { suspended: !person.suspended_at }, { preserveScroll: true })}
                                    >
                                        {person.suspended_at ? 'Back in use' : 'Suspend'}
                                    </Button>
                                </Row>
                            )}
                            <Row title="Their data" text="Everything Hub knows about them in one file, for a request of access.">
                                <Button variant="outline" asChild>
                                    <a href={`${base}/export`}>Download</a>
                                </Button>
                            </Row>
                            {!is_me && (
                                <Row title="Delete the account" text="Their commits stay in the repositories, as in every Git history.">
                                    <DeleteAccount person={person} only_owner_of={only_owner_of} others={others} />
                                </Row>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}

function Row({ title, text, children }: { title: string; text: string; children: ReactNode }) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-3">
            <div className="min-w-48 flex-1">
                <p className="text-sm font-medium">{title}</p>
                <p className="text-muted-foreground text-xs">{text}</p>
            </div>
            {children}
        </div>
    );
}

function DeleteAccount({ person, only_owner_of, others }: Pick<Props, 'person' | 'only_owner_of' | 'others'>) {
    const form = useForm<{ confirmation: string; successor: string; erase: boolean }>({ confirmation: '', successor: '', erase: false });
    const needsSuccessor = only_owner_of.length > 0;
    const errors = form.errors as Record<string, string>;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.delete(urls.person(person.id));
    };

    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button variant="destructive">Delete</Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Delete the account of {person.name}?</DialogTitle>
                        <DialogDescription>
                            Their tokens, keys and places in the projects go with it. To keep them, suspend the account.
                        </DialogDescription>
                    </DialogHeader>
                    {needsSuccessor && (
                        <div className="grid gap-2">
                            <Label htmlFor="successor">The new owner of {only_owner_of.join(', ')}</Label>
                            <Select value={form.data.successor} onValueChange={(value) => form.setData('successor', value)}>
                                <SelectTrigger id="successor">
                                    <SelectValue placeholder="Choose a person" />
                                </SelectTrigger>
                                <SelectContent>
                                    {others.map((other) => (
                                        <SelectItem key={other.id} value={String(other.id)}>
                                            {other.name} ({other.email})
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.successor} />
                        </div>
                    )}
                    <div className="flex items-start gap-2">
                        <Checkbox id="erase" checked={form.data.erase} onCheckedChange={(checked) => form.setData('erase', checked === true)} />
                        <Label htmlFor="erase" className="leading-5 font-normal">
                            Take their name out of the security log too, for a request of erasure. The lines stay and stop saying who.
                        </Label>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="confirmation">
                            Write <span className="font-mono">{person.email}</span> to confirm
                        </Label>
                        <Input
                            id="confirmation"
                            value={form.data.confirmation}
                            onChange={(e) => form.setData('confirmation', e.target.value)}
                            autoComplete="off"
                        />
                        <InputError message={errors.confirmation ?? errors.account} />
                    </div>
                    <DialogFooter>
                        <Button
                            variant="destructive"
                            disabled={
                                form.processing ||
                                form.data.confirmation.trim().toLowerCase() !== person.email ||
                                (needsSuccessor && !form.data.successor)
                            }
                        >
                            Delete for good
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
