import InputError from '@/components/input-error';
import { NotAMember, projectBreadcrumbs, ProjectTitle } from '@/components/project';
import { RoleSelect } from '@/components/role-select';
import { SecretLink } from '@/components/secret-link';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { formatDate, plural, timeAgo, urls } from '@/lib/hub';
import { type Abilities, type Option, type ProjectInfo } from '@/types/hub';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { type FormEventHandler } from 'react';

interface MemberRow {
    id: number;
    name: string;
    email: string;
    role: string;
    since: number | null;
    last_active_at: number | null;
    suspended: boolean;
    me: boolean;
}

interface InvitationRow {
    id: number;
    email: string;
    role: string;
    by: string | null;
    expires_at: number;
    expired: boolean;
}

interface Props {
    project: ProjectInfo;
    can: Abilities;
    members: MemberRow[];
    invitations: InvitationRow[];
    known: { name: string; email: string }[];
    roles: (Option & { description: string })[];
    may_invite: boolean;
}

export default function ProjectMembers({ project, can, members, invitations, known, roles, may_invite }: Props) {
    const base = urls.members(project.slug);
    const invitationUrl = (id: number) => `/projects/${project.slug}/-/invitations/${id}`;
    const form = useForm({ email: '', role: 'developer' });
    const problems = usePage().props.errors as Record<string, string>;
    const labelOf = (role: string) => roles.find((option) => option.value === role)?.label ?? role;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(base, { preserveScroll: true, onSuccess: () => form.reset('email') });
    };

    const remove = (member: MemberRow) => {
        if (window.confirm(member.me ? `Leave ${project.name}?` : `Remove ${member.name} from ${project.name}? They lose its code at once.`)) {
            router.delete(`${base}/${member.id}`, { preserveScroll: true });
        }
    };

    return (
        <AppLayout breadcrumbs={projectBreadcrumbs(project, { title: 'Members', href: base })}>
            <Head title={`Members · ${project.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <ProjectTitle project={project} can={can} tab="Members" />
                <NotAMember can={can} />
                <SecretLink />

                <div className="grid items-start gap-4 lg:grid-cols-3">
                    <div className="grid gap-4 lg:col-span-2">
                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">Members</CardTitle>
                                <CardDescription>
                                    {plural(members.length, 'person', 'people')} with access to every repository of {project.name}
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <InputError message={problems.role && !form.errors.role ? problems.role : problems.member} className="mb-3" />
                                <ul className="divide-y">
                                    {members.map((member) => (
                                        <li key={member.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 first:pt-0 last:pb-0">
                                            <div className="min-w-48 flex-1">
                                                <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                                                    {member.name}
                                                    {member.me && <Badge variant="outline">You</Badge>}
                                                    {member.suspended && <Badge variant="destructive">Suspended</Badge>}
                                                </p>
                                                <p className="text-muted-foreground truncate text-xs">
                                                    {member.email} ·{' '}
                                                    {member.last_active_at ? `here ${timeAgo(member.last_active_at)}` : 'not seen yet'}
                                                </p>
                                            </div>
                                            <RoleSelect
                                                roles={roles}
                                                value={member.role}
                                                label={`Role of ${member.name}`}
                                                onChange={(role) => router.put(`${base}/${member.id}`, { role }, { preserveScroll: true })}
                                            />
                                            <Button variant="outline" size="sm" onClick={() => remove(member)}>
                                                {member.me ? 'Leave' : 'Remove'}
                                            </Button>
                                        </li>
                                    ))}
                                    {members.length === 0 && <li className="text-muted-foreground text-sm">Nobody is in this project.</li>}
                                </ul>
                            </CardContent>
                        </Card>

                        {invitations.length > 0 && (
                            <Card>
                                <CardHeader>
                                    <CardTitle className="text-base">Invited</CardTitle>
                                    <CardDescription>They have no account yet. They are in as soon as they open their link.</CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <ul className="divide-y">
                                        {invitations.map((invitation) => (
                                            <li key={invitation.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 py-3 first:pt-0 last:pb-0">
                                                <div className="min-w-48 flex-1">
                                                    <p className="truncate text-sm font-medium">{invitation.email}</p>
                                                    <p className="text-muted-foreground text-xs">
                                                        {invitation.by ? `Invited by ${invitation.by}` : 'Invited'} ·{' '}
                                                        {invitation.expired ? 'the link has expired' : `until ${formatDate(invitation.expires_at)}`}
                                                    </p>
                                                </div>
                                                <Badge variant="secondary">{labelOf(invitation.role)}</Badge>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => router.post(invitationUrl(invitation.id), {}, { preserveScroll: true })}
                                                >
                                                    New link
                                                </Button>
                                                <Button
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => router.delete(invitationUrl(invitation.id), { preserveScroll: true })}
                                                >
                                                    Withdraw
                                                </Button>
                                            </li>
                                        ))}
                                    </ul>
                                </CardContent>
                            </Card>
                        )}
                    </div>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Add somebody</CardTitle>
                            <CardDescription>
                                {may_invite
                                    ? 'Whoever has an account is in at once. The others get an invitation.'
                                    : 'They need an account on this Hub: an administrator makes it.'}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={submit} className="grid gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="member-email">Email address</Label>
                                    <Input
                                        id="member-email"
                                        type="email"
                                        list="known-people"
                                        value={form.data.email}
                                        onChange={(e) => form.setData('email', e.target.value.toLowerCase())}
                                        placeholder="sara@example.com"
                                        autoComplete="off"
                                        required
                                    />
                                    <datalist id="known-people">
                                        {known.map((person) => (
                                            <option key={person.email} value={person.email}>
                                                {person.name}
                                            </option>
                                        ))}
                                    </datalist>
                                    <InputError message={form.errors.email} />
                                </div>
                                <fieldset className="grid gap-2">
                                    <legend className="mb-2 text-sm font-medium">Role</legend>
                                    {roles.map((role) => (
                                        <label
                                            key={role.value}
                                            className="has-checked:border-foreground flex cursor-pointer gap-3 rounded-md border p-3 text-sm"
                                        >
                                            <input
                                                type="radio"
                                                name="role"
                                                value={role.value}
                                                checked={form.data.role === role.value}
                                                onChange={() => form.setData('role', role.value)}
                                                className="accent-foreground mt-0.5"
                                            />
                                            <span>
                                                <span className="font-medium">{role.label}</span>
                                                <span className="text-muted-foreground block text-xs">{role.description}</span>
                                            </span>
                                        </label>
                                    ))}
                                    <InputError message={form.errors.role} />
                                </fieldset>
                                <Button disabled={form.processing}>Add to {project.name}</Button>
                            </form>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}
