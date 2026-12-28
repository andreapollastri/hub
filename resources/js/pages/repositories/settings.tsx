import { BranchRules } from '@/components/branch-rules';
import { DeleteByName } from '@/components/delete-by-name';
import InputError from '@/components/input-error';
import { NotAMember } from '@/components/project';
import { repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { plural, urls } from '@/lib/hub';
import { type BranchRule, type Option, type RepositoryPageProps } from '@/types/hub';
import { Head, useForm } from '@inertiajs/react';
import { type FormEventHandler } from 'react';

interface Props extends RepositoryPageProps {
    branches: string[];
    targets: Option[];
    rules: BranchRule[];
    counts: { pipelines: number; packages: number; webhooks: number; deploy_tokens: number };
}

export default function RepositorySettings({ project, repository, can, branches, targets, rules, counts }: Props) {
    const url = urls.repositorySettings(project.slug, repository.slug);
    const form = useForm({ name: repository.slug, description: repository.description ?? '', default_branch: repository.default_branch });
    // The server derives the address from the name and reports problems under "slug".
    const errors = form.errors as Partial<Record<'name' | 'slug' | 'description' | 'default_branch', string>>;
    const move = useForm({ project: '' });
    const renamed = form.data.name !== repository.slug;
    const goes = [
        counts.pipelines > 0 && plural(counts.pipelines, 'pipeline run', 'pipeline runs'),
        counts.webhooks > 0 && plural(counts.webhooks, 'webhook', 'webhooks'),
        counts.deploy_tokens > 0 && plural(counts.deploy_tokens, 'deploy token', 'deploy tokens'),
    ].filter(Boolean);

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.put(url, { preserveScroll: true });
    };

    const submitMove: FormEventHandler = (event) => {
        event.preventDefault();
        move.post(`${url}/move`, { preserveScroll: true });
    };

    return (
        <AppLayout breadcrumbs={[...repositoryBreadcrumbs(project, repository), { title: 'Settings', href: url }]}>
            <Head title={`Settings · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Settings" />
                <NotAMember can={can} />

                <div className="grid max-w-3xl gap-4">
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">The repository</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={submit} className="grid gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="name">Name</Label>
                                    <Input
                                        id="name"
                                        value={form.data.name}
                                        onChange={(e) => form.setData('name', e.target.value.toLowerCase())}
                                        className="font-mono"
                                        disabled={!can.own}
                                        required
                                    />
                                    <p className="text-muted-foreground text-xs">
                                        {!can.own
                                            ? 'Only an owner of the project changes it.'
                                            : renamed
                                              ? 'The address changes with it. Clones and links with the old one go on working, until another repository takes the name.'
                                              : 'It is also the address.'}
                                    </p>
                                    <InputError message={errors.slug ?? errors.name} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="description">Description</Label>
                                    <Input
                                        id="description"
                                        value={form.data.description}
                                        onChange={(e) => form.setData('description', e.target.value)}
                                    />
                                    <InputError message={errors.description} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="default-branch">Default branch</Label>
                                    <Select
                                        value={form.data.default_branch}
                                        onValueChange={(value) => form.setData('default_branch', value)}
                                        disabled={branches.length === 0}
                                    >
                                        <SelectTrigger id="default-branch" className="font-mono">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {(branches.length === 0 ? [repository.default_branch] : branches).map((branch) => (
                                                <SelectItem key={branch} value={branch} className="font-mono">
                                                    {branch}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <p className="text-muted-foreground text-xs">
                                        What a clone checks out, and what the page of the repository opens on.
                                    </p>
                                    <InputError message={errors.default_branch} />
                                </div>
                                <div className="flex items-center gap-3">
                                    <Button disabled={form.processing || !form.isDirty}>Save</Button>
                                    {form.recentlySuccessful && <span className="text-muted-foreground text-sm">Saved</span>}
                                </div>
                            </form>
                        </CardContent>
                    </Card>

                    <BranchRules rules={rules} url={`${url}/branches`} own={can.own} branches={branches} main={repository.default_branch} />

                    {can.own && (
                        <>
                            <Card>
                                <CardHeader>
                                    <CardTitle className="text-base">Move to another project</CardTitle>
                                    <CardDescription>
                                        The members of that project reach it from then on, and the ones of {project.name} no more. Its pipelines get
                                        the secrets of that project. Webhooks, deploy tokens and private packages go with it.
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    {targets.length === 0 ? (
                                        <p className="text-muted-foreground text-sm">
                                            There is no other project you are an owner or a maintainer of.
                                        </p>
                                    ) : (
                                        <form onSubmit={submitMove} className="grid gap-2">
                                            <div className="flex flex-wrap gap-2">
                                                <Select value={move.data.project} onValueChange={(value) => move.setData('project', value)}>
                                                    <SelectTrigger className="min-w-0 flex-1" aria-label="Project">
                                                        <SelectValue placeholder="Choose a project" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        {targets.map((target) => (
                                                            <SelectItem key={target.value} value={target.value}>
                                                                {target.label}
                                                            </SelectItem>
                                                        ))}
                                                    </SelectContent>
                                                </Select>
                                                <Button variant="outline" disabled={move.processing || move.data.project === ''}>
                                                    Move
                                                </Button>
                                            </div>
                                            <InputError message={move.errors.project} />
                                        </form>
                                    )}
                                </CardContent>
                            </Card>

                            <Card>
                                <CardHeader>
                                    <CardTitle className="text-base">Delete the repository</CardTitle>
                                    <CardDescription>
                                        What the backups hold stays there until it is old enough, and can come back from there.
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <DeleteByName what="repository" name={repository.slug} url={url}>
                                        <p>
                                            Its branches, tags and whole history are deleted from this server
                                            {goes.length > 0 ? `, with ${goes.join(', ')}` : ''}.
                                        </p>
                                        {counts.packages > 0 && (
                                            <p>
                                                The private package made from it stops being served. Its name stays reserved, so nobody can take it on
                                                Packagist and reach your projects.
                                            </p>
                                        )}
                                    </DeleteByName>
                                </CardContent>
                            </Card>
                        </>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
