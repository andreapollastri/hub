import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { copyText, timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type Commit, type ProjectInfo, type RepositoryInfo } from '@/types/hub';
import { Link, router } from '@inertiajs/react';
import { Check, Code, Copy, Download, GitBranch, Webhook, Workflow } from 'lucide-react';
import { Fragment, useState, type ReactNode } from 'react';

/** Top-bar breadcrumbs for every page inside a repository. */
export function repositoryBreadcrumbs(project: ProjectInfo, repository: RepositoryInfo): BreadcrumbItem[] {
    return [
        { title: 'Projects', href: urls.projects() },
        { title: project.name, href: urls.project(project.slug) },
        { title: repository.name, href: urls.repository(project.slug, repository.slug) },
    ];
}

export function RepositoryTitle({ project, repository, children }: { project: ProjectInfo; repository: RepositoryInfo; children?: ReactNode }) {
    return (
        <div className="flex flex-wrap items-end justify-between gap-4">
            <div className="min-w-0">
                <h1 className="text-2xl font-semibold tracking-tight">
                    <Link href={urls.project(project.slug)} className="text-muted-foreground font-normal hover:underline">
                        {project.name}
                    </Link>
                    <span className="text-muted-foreground font-normal"> / </span>
                    <Link href={urls.repository(project.slug, repository.slug)} className="hover:underline">
                        {repository.name}
                    </Link>
                </h1>
                {repository.description && <p className="text-muted-foreground text-sm">{repository.description}</p>}
            </div>
            <div className="flex flex-wrap items-center gap-2">{children}</div>
        </div>
    );
}

/** From the code of a repository to its pipelines, and back. */
export function PipelinesButton({ project, repository }: { project: ProjectInfo; repository: RepositoryInfo }) {
    return (
        <Button variant="outline" asChild>
            <Link href={urls.pipelines(project.slug, repository.slug)}>
                <Workflow />
                Pipelines
            </Link>
        </Button>
    );
}

/** Deploy tokens and webhooks, for whoever manages the repository. */
export function IntegrationsButton({ project, repository }: { project: ProjectInfo; repository: RepositoryInfo }) {
    return (
        <Button variant="outline" asChild>
            <Link href={urls.integrations(project.slug, repository.slug)}>
                <Webhook />
                Integrations
            </Link>
        </Button>
    );
}

export function CodeButton({ project, repository }: { project: ProjectInfo; repository: RepositoryInfo }) {
    return (
        <Button variant="outline" asChild>
            <Link href={urls.repository(project.slug, repository.slug)}>
                <Code />
                Code
            </Link>
        </Button>
    );
}

export function CopyButton({ text, label = 'Copy' }: { text: string; label?: string }) {
    const [state, setState] = useState<'idle' | 'copied' | 'failed'>('idle');

    const copy = async () => {
        setState((await copyText(text)) ? 'copied' : 'failed');
        setTimeout(() => setState('idle'), 1500);
    };

    return (
        <Button type="button" variant="outline" onClick={copy}>
            {state === 'copied' ? <Check /> : <Copy />}
            {state === 'copied' ? 'Copied' : state === 'failed' ? 'Copy failed' : label}
        </Button>
    );
}

export function CloneDialog({ repository }: { repository: RepositoryInfo }) {
    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button variant="outline">
                    <Copy />
                    Clone
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Clone {repository.name}</DialogTitle>
                    <DialogDescription>
                        Git asks for a user name and a password. Use any user name and an{' '}
                        <Link href={urls.tokens()} className="text-foreground font-medium underline underline-offset-4">
                            access token
                        </Link>{' '}
                        as the password.
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-2">
                    <Label htmlFor="clone-https">HTTPS</Label>
                    <div className="flex gap-2">
                        <Input
                            id="clone-https"
                            readOnly
                            value={repository.clone_url}
                            className="font-mono text-[13px]"
                            onFocus={(e) => e.target.select()}
                        />
                        <CopyButton text={repository.clone_url} />
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}

export function DownloadZipButton({ project, repository, revision }: { project: ProjectInfo; repository: RepositoryInfo; revision: string }) {
    return (
        <Button variant="outline" asChild>
            <a href={urls.archive(project.slug, repository.slug, revision)}>
                <Download />
                Download ZIP
            </a>
        </Button>
    );
}

/** Branch selector plus the path inside the repository. */
export function RevisionBar({
    project,
    repository,
    revision,
    branches,
    path,
    children,
}: {
    project: ProjectInfo;
    repository: RepositoryInfo;
    revision: string;
    branches: string[];
    path: string;
    children?: ReactNode;
}) {
    const options = branches.includes(revision) ? branches : [revision, ...branches];
    const segments = path === '' ? [] : path.split('/');

    return (
        <div className="flex flex-wrap items-center gap-3">
            <Select value={revision} onValueChange={(value) => router.visit(urls.tree(project.slug, repository.slug, value))}>
                <SelectTrigger className="w-auto max-w-64 gap-2" aria-label="Branch">
                    <GitBranch className="size-4 shrink-0" />
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    {options.map((option) => (
                        <SelectItem key={option} value={option}>
                            {option}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
            <nav aria-label="Path" className="flex min-w-0 flex-wrap items-center gap-1.5 font-mono text-[13px]">
                <Link href={urls.tree(project.slug, repository.slug, revision)} className="font-medium hover:underline">
                    {repository.name}
                </Link>
                {segments.map((segment, index) => {
                    const last = index === segments.length - 1;

                    return (
                        <Fragment key={index}>
                            <span className="text-muted-foreground">/</span>
                            {last ? (
                                <span className="font-medium">{segment}</span>
                            ) : (
                                <Link
                                    href={urls.tree(project.slug, repository.slug, revision, segments.slice(0, index + 1).join('/'))}
                                    className="hover:underline"
                                >
                                    {segment}
                                </Link>
                            )}
                        </Fragment>
                    );
                })}
            </nav>
            <div className="ml-auto flex flex-wrap items-center gap-2">{children}</div>
        </div>
    );
}

/** One line about the commit that last touched what is on screen. */
export function CommitBar({ commit }: { commit: Commit | null }) {
    if (!commit) {
        return null;
    }

    return (
        <div className="bg-muted/50 flex flex-wrap items-center gap-x-3 gap-y-1 border-b px-4 py-2.5 text-sm">
            <span className="font-medium">{commit.author_name}</span>
            <span className="min-w-0 flex-1 truncate">{commit.subject}</span>
            <span className="text-muted-foreground font-mono text-[13px]">{commit.short}</span>
            <span className="text-muted-foreground">{timeAgo(commit.date)}</span>
        </div>
    );
}
