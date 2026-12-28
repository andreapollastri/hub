import { CodeEditor } from '@/components/code-editor';
import InputError from '@/components/input-error';
import { repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { languageFor } from '@/lib/highlight';
import { urls } from '@/lib/hub';
import { type RepositoryPageProps } from '@/types/hub';
import { Head, Link, useForm } from '@inertiajs/react';
import { GitBranch } from 'lucide-react';
import { type FormEventHandler } from 'react';

interface Props extends RepositoryPageProps {
    revision: string;
    path: string;
    base: string;
    content: string;
    suggested_branch: string;
}

export default function RepositoryEdit({ project, repository, can, revision, path, base, content, suggested_branch }: Props) {
    const name = path.split('/').pop()!;

    const form = useForm<{ content: string; message: string; target: 'current' | 'new'; branch: string; base: string }>({
        content,
        message: `Update ${name}`,
        target: 'current',
        branch: suggested_branch,
        base,
    });

    const changed = form.data.content !== content;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.put(urls.edit(project.slug, repository.slug, revision, path));
    };

    return (
        <AppLayout
            breadcrumbs={[
                ...repositoryBreadcrumbs(project, repository),
                { title: 'Edit', href: urls.edit(project.slug, repository.slug, revision, path) },
            ]}
        >
            <Head title={`Edit ${name} · ${repository.name}`} />
            <form onSubmit={submit} className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Code" />

                <Card className="overflow-hidden">
                    <div className="flex flex-wrap items-center gap-3 border-b px-4 py-2.5">
                        <Badge variant="outline" className="gap-1 font-mono font-normal">
                            <GitBranch className="size-3" />
                            {revision}
                        </Badge>
                        <span className="font-mono text-[13px] font-medium">{path}</span>
                        {changed && <Badge variant="secondary">Unsaved changes</Badge>}
                    </div>
                    <CodeEditor
                        id="file-content"
                        value={form.data.content}
                        onChange={(value) => form.setData('content', value)}
                        language={languageFor(path)}
                    />
                </Card>
                <InputError message={form.errors.content} />

                <Card className="grid gap-4 p-6">
                    <div>
                        <h2 className="leading-none font-semibold">Commit changes</h2>
                        <p className="text-muted-foreground mt-1.5 text-sm">The commit is made in your name.</p>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="commit-message">Commit message</Label>
                        <Input
                            id="commit-message"
                            value={form.data.message}
                            onChange={(e) => form.setData('message', e.target.value)}
                            required
                            maxLength={200}
                        />
                        <InputError message={form.errors.message} />
                    </div>
                    <fieldset className="grid gap-3">
                        <legend className="sr-only">Where to commit</legend>
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="radio"
                                name="target"
                                className="accent-primary size-4"
                                checked={form.data.target === 'current'}
                                onChange={() => form.setData('target', 'current')}
                            />
                            <span>
                                Commit directly to <span className="font-mono text-[13px]">{revision}</span>
                            </span>
                        </label>
                        <label className="flex items-center gap-2 text-sm">
                            <input
                                type="radio"
                                name="target"
                                className="accent-primary size-4"
                                checked={form.data.target === 'new'}
                                onChange={() => form.setData('target', 'new')}
                            />
                            Create a new branch for this commit
                        </label>
                        {form.data.target === 'new' && (
                            <div className="grid gap-2 pl-6">
                                <Label htmlFor="commit-branch">Branch name</Label>
                                <Input
                                    id="commit-branch"
                                    value={form.data.branch}
                                    onChange={(e) => form.setData('branch', e.target.value)}
                                    className="max-w-sm font-mono text-[13px]"
                                    required
                                />
                                <InputError message={form.errors.branch} />
                            </div>
                        )}
                    </fieldset>
                    <div className="flex flex-wrap gap-2">
                        <Button type="submit" disabled={form.processing || !changed}>
                            Commit changes
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={urls.blob(project.slug, repository.slug, revision, path)}>Cancel</Link>
                        </Button>
                    </div>
                </Card>
            </form>
        </AppLayout>
    );
}
