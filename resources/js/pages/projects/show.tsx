import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { plural, timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type Abilities, type Member, type ProjectInfo, type RepositorySummary } from '@/types/hub';
import { Head, Link, useForm } from '@inertiajs/react';
import { GitBranch, KeyRound, Plus, ScrollText } from 'lucide-react';
import { type FormEventHandler } from 'react';

interface Props {
    project: ProjectInfo;
    repositories: RepositorySummary[];
    members: Member[];
    can: Abilities & { audit: boolean };
}

export default function ProjectShow({ project, repositories, members, can }: Props) {
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Projects', href: urls.projects() },
        { title: project.name, href: urls.project(project.slug) },
    ];

    const form = useForm<{ name: string; description: string; readme: boolean }>({ name: '', description: '', readme: true });
    // The server derives the address from the name and reports problems under "slug".
    const errors = form.errors as Partial<Record<'name' | 'slug' | 'description', string>>;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(urls.repositories(project.slug));
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={project.name} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="text-2xl font-semibold tracking-tight">{project.name}</h1>
                            {project.stack && <Badge variant="outline">{project.stack}</Badge>}
                        </div>
                        {project.description && <p className="text-muted-foreground text-sm">{project.description}</p>}
                    </div>
                    {can.manage && (
                        <div className="flex flex-wrap items-center gap-2">
                            {can.audit && (
                                <Button variant="outline" asChild>
                                    <Link href={urls.audit(project.slug)}>
                                        <ScrollText />
                                        Security log
                                    </Link>
                                </Button>
                            )}
                            <Button variant="outline" asChild>
                                <Link href={urls.secrets(project.slug)}>
                                    <KeyRound />
                                    Secrets
                                </Link>
                            </Button>
                            <Dialog>
                                <DialogTrigger asChild>
                                    <Button>
                                        <Plus />
                                        New repository
                                    </Button>
                                </DialogTrigger>
                                <DialogContent>
                                    <form onSubmit={submit} className="grid gap-4">
                                        <DialogHeader>
                                            <DialogTitle>New repository</DialogTitle>
                                            <DialogDescription>Every member of {project.name} gets access according to their role.</DialogDescription>
                                        </DialogHeader>
                                        <div className="grid gap-2">
                                            <Label htmlFor="repository-name">Name</Label>
                                            <Input
                                                id="repository-name"
                                                value={form.data.name}
                                                onChange={(e) => form.setData('name', e.target.value)}
                                                placeholder="shop-api"
                                                className="font-mono"
                                                required
                                                autoFocus
                                            />
                                            <p className="text-muted-foreground text-xs">Lowercase letters, digits, dots, dashes and underscores.</p>
                                            <InputError message={errors.slug ?? errors.name} />
                                        </div>
                                        <div className="grid gap-2">
                                            <Label htmlFor="repository-description">Description</Label>
                                            <Input
                                                id="repository-description"
                                                value={form.data.description}
                                                onChange={(e) => form.setData('description', e.target.value)}
                                                placeholder="What lives in this repository"
                                            />
                                            <InputError message={errors.description} />
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <Checkbox
                                                id="repository-readme"
                                                checked={form.data.readme}
                                                onCheckedChange={(checked) => form.setData('readme', checked === true)}
                                            />
                                            <Label htmlFor="repository-readme" className="font-normal">
                                                Start with a README, so the repository can be cloned right away
                                            </Label>
                                        </div>
                                        <DialogFooter>
                                            <Button type="submit" disabled={form.processing}>
                                                Create repository
                                            </Button>
                                        </DialogFooter>
                                    </form>
                                </DialogContent>
                            </Dialog>
                        </div>
                    )}
                </div>

                <div className="grid items-start gap-4 lg:grid-cols-3">
                    <Card className="lg:col-span-2">
                        <CardHeader>
                            <CardTitle className="text-base">Repositories</CardTitle>
                            <CardDescription>{plural(repositories.length, 'repository', 'repositories')} in this project</CardDescription>
                        </CardHeader>
                        <CardContent>
                            {repositories.length === 0 ? (
                                <p className="text-muted-foreground text-sm">
                                    {can.manage ? 'No repositories yet. Create the first one to start pushing code.' : 'No repositories yet.'}
                                </p>
                            ) : (
                                <ul className="divide-y">
                                    {repositories.map((repository) => (
                                        <li key={repository.slug} className="flex flex-wrap items-center gap-x-4 gap-y-1 py-3 first:pt-0 last:pb-0">
                                            <div className="min-w-0 flex-1">
                                                <Link
                                                    href={urls.repository(project.slug, repository.slug)}
                                                    className="font-mono text-sm font-medium underline-offset-4 hover:underline"
                                                >
                                                    {repository.name}
                                                </Link>
                                                {repository.description && (
                                                    <p className="text-muted-foreground truncate text-sm">{repository.description}</p>
                                                )}
                                            </div>
                                            <Badge variant="secondary" className="gap-1 font-mono font-normal">
                                                <GitBranch className="size-3" />
                                                {repository.default_branch}
                                            </Badge>
                                            <span className="text-muted-foreground text-xs">
                                                {repository.pushed_at ? `Updated ${timeAgo(repository.pushed_at)}` : 'Empty'}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Members</CardTitle>
                            <CardDescription>{plural(members.length, 'person', 'people')} with access</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <ul className="divide-y">
                                {members.map((member) => (
                                    <li key={member.email} className="flex items-center gap-3 py-2.5 first:pt-0 last:pb-0">
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-medium">{member.name}</p>
                                            <p className="text-muted-foreground truncate text-xs">{member.email}</p>
                                        </div>
                                        <Badge variant="secondary">{member.role}</Badge>
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}
