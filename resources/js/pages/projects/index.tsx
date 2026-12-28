import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { plural, timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type Option, type ProjectSummary } from '@/types/hub';
import { Head, Link, useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState, type FormEventHandler } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Projects', href: urls.projects() }];

export default function ProjectsIndex({ projects, stacks, may_create }: { projects: ProjectSummary[]; stacks: Option[]; may_create: boolean }) {
    const [filter, setFilter] = useState('');
    const form = useForm({ name: '', description: '', stack: stacks[0]?.value ?? 'laravel' });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(urls.projects());
    };

    const shown = projects.filter((project) =>
        `${project.name} ${project.description ?? ''} ${project.stack}`.toLowerCase().includes(filter.trim().toLowerCase()),
    );

    const newProject = may_create && (
        <Dialog>
            <DialogTrigger asChild>
                <Button>
                    <Plus />
                    New project
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>New project</DialogTitle>
                        <DialogDescription>A project keeps its repositories and people in one place. You become its owner.</DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="project-name">Name</Label>
                        <Input
                            id="project-name"
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            placeholder="Shop Platform"
                            required
                            autoFocus
                        />
                        <InputError message={form.errors.name} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="project-description">Description</Label>
                        <Input
                            id="project-description"
                            value={form.data.description}
                            onChange={(e) => form.setData('description', e.target.value)}
                            placeholder="Storefront API, admin panel and SDK"
                        />
                        <InputError message={form.errors.description} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="project-stack">Stack</Label>
                        <Select value={form.data.stack} onValueChange={(value) => form.setData('stack', value)}>
                            <SelectTrigger id="project-stack">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {stacks.map((stack) => (
                                    <SelectItem key={stack.value} value={stack.value}>
                                        {stack.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <InputError message={form.errors.stack} />
                    </div>
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            Create project
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Projects" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Projects</h1>
                        <p className="text-muted-foreground text-sm">A project keeps its repositories and people in one place.</p>
                    </div>
                    {newProject}
                </div>

                {projects.length === 0 ? (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">No projects yet</CardTitle>
                            <CardDescription>Create your first project, then add a repository and push your code.</CardDescription>
                        </CardHeader>
                    </Card>
                ) : (
                    <>
                        <div className="flex flex-wrap items-center gap-3">
                            <Input
                                type="search"
                                value={filter}
                                onChange={(e) => setFilter(e.target.value)}
                                placeholder="Filter projects…"
                                aria-label="Filter projects"
                                className="max-w-xs"
                            />
                            <span className="text-muted-foreground text-xs">{plural(shown.length, 'project', 'projects')}</span>
                        </div>
                        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                            {shown.map((project) => (
                                <Link key={project.slug} href={urls.project(project.slug)} className="group rounded-xl">
                                    <Card className="group-hover:border-ring h-full transition-colors">
                                        <CardHeader>
                                            <div className="flex items-start justify-between gap-3">
                                                <CardTitle className="text-base leading-snug">{project.name}</CardTitle>
                                                <Badge variant="outline">{project.stack}</Badge>
                                            </div>
                                            {project.description && <CardDescription>{project.description}</CardDescription>}
                                        </CardHeader>
                                        <CardContent className="text-muted-foreground flex flex-wrap items-center gap-x-2 gap-y-1 text-xs">
                                            <span>{plural(project.repositories_count, 'repository', 'repositories')}</span>
                                            <span>·</span>
                                            <span>{plural(project.members_count, 'member', 'members')}</span>
                                            <span>·</span>
                                            <span>You are {project.role.toLowerCase()}</span>
                                            <span className="ml-auto">Updated {timeAgo(project.updated_at)}</span>
                                        </CardContent>
                                    </Card>
                                </Link>
                            ))}
                        </div>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
