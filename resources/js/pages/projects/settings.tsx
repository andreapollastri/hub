import { DeleteByName } from '@/components/delete-by-name';
import InputError from '@/components/input-error';
import { NotAMember, projectBreadcrumbs, ProjectTitle } from '@/components/project';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { plural, urls } from '@/lib/hub';
import { type Abilities, type Option, type ProjectInfo } from '@/types/hub';
import { Head, Link, useForm } from '@inertiajs/react';
import { type FormEventHandler } from 'react';

interface Props {
    project: ProjectInfo;
    can: Abilities;
    stack: string;
    stacks: Option[];
    repositories: { slug: string; description: string | null }[];
    packages_count: number;
}

export default function ProjectSettings({ project, can, stack, stacks, repositories, packages_count }: Props) {
    const url = urls.projectSettings(project.slug);
    const form = useForm({ name: project.name, slug: project.slug, description: project.description ?? '', stack });
    const renamed = form.data.slug !== project.slug;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.put(url, { preserveScroll: true });
    };

    return (
        <AppLayout breadcrumbs={projectBreadcrumbs(project, { title: 'Settings', href: url })}>
            <Head title={`Settings · ${project.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <ProjectTitle project={project} can={can} tab="Settings" />
                <NotAMember can={can} />

                <div className="grid max-w-3xl gap-4">
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">The project</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={submit} className="grid gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="name">Name</Label>
                                    <Input id="name" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} required />
                                    <InputError message={form.errors.name} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="slug">Address</Label>
                                    <Input
                                        id="slug"
                                        value={form.data.slug}
                                        onChange={(e) => form.setData('slug', e.target.value.toLowerCase())}
                                        className="font-mono"
                                        required
                                    />
                                    <p className="text-muted-foreground text-xs">
                                        {renamed ? (
                                            <>
                                                Every address changes from <span className="font-mono">{project.slug}/…</span> to{' '}
                                                <span className="font-mono">{form.data.slug || '…'}/…</span>. Clones and links with the old one go on
                                                working, until another project takes the name.
                                            </>
                                        ) : (
                                            'The first part of the address of every repository: lowercase letters, digits and dashes.'
                                        )}
                                    </p>
                                    <InputError message={form.errors.slug} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="description">Description</Label>
                                    <Input
                                        id="description"
                                        value={form.data.description}
                                        onChange={(e) => form.setData('description', e.target.value)}
                                    />
                                    <InputError message={form.errors.description} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="stack">Stack</Label>
                                    <Select value={form.data.stack} onValueChange={(value) => form.setData('stack', value)}>
                                        <SelectTrigger id="stack">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {stacks.map((option) => (
                                                <SelectItem key={option.value} value={option.value}>
                                                    {option.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <InputError message={form.errors.stack} />
                                </div>
                                <div className="flex items-center gap-3">
                                    <Button disabled={form.processing || !form.isDirty}>Save</Button>
                                    {form.recentlySuccessful && <span className="text-muted-foreground text-sm">Saved</span>}
                                </div>
                            </form>
                        </CardContent>
                    </Card>

                    {repositories.length > 0 && (
                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">Its repositories</CardTitle>
                                <CardDescription>
                                    Each one has settings of its own: its name, its default branch, the project it is in.
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <ul className="divide-y">
                                    {repositories.map((repository) => (
                                        <li key={repository.slug} className="flex items-center justify-between gap-4 py-2.5 first:pt-0 last:pb-0">
                                            <div className="min-w-0">
                                                <p className="font-mono text-sm font-medium">{repository.slug}</p>
                                                {repository.description && (
                                                    <p className="text-muted-foreground truncate text-xs">{repository.description}</p>
                                                )}
                                            </div>
                                            <Button variant="outline" size="sm" asChild>
                                                <Link href={urls.repositorySettings(project.slug, repository.slug)}>Settings</Link>
                                            </Button>
                                        </li>
                                    ))}
                                </ul>
                            </CardContent>
                        </Card>
                    )}

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Delete the project</CardTitle>
                            <CardDescription>With everything in it. What the backups hold stays there until it is old enough.</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <DeleteByName what="project" name={project.slug} url={url}>
                                <p>
                                    {repositories.length === 0
                                        ? 'It has no repositories.'
                                        : `${plural(repositories.length, 'repository goes', 'repositories go')} with it: ${repositories.map((repository) => repository.slug).join(', ')}. So do their pipelines, webhooks and deploy tokens.`}
                                </p>
                                {packages_count > 0 && (
                                    <p>
                                        {plural(packages_count, 'private package stops', 'private packages stop')} being served. The names stay
                                        reserved, so nobody can take them on Packagist or npm and reach your projects.
                                    </p>
                                )}
                            </DeleteByName>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}
