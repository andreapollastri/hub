import { StatusIcon } from '@/components/pipeline';
import { SectionTabs } from '@/components/section-tabs';
import { Button } from '@/components/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { type Abilities, type Commit, type PipelineSummary, type ProjectInfo, type RepositoryInfo } from '@/types/hub';
import { Link, router, usePage } from '@inertiajs/react';
import { Download, GitBranch } from 'lucide-react';
import { Fragment, type ReactNode } from 'react';

/** Top-bar breadcrumbs for every page inside a repository. */
export function repositoryBreadcrumbs(project: ProjectInfo, repository: RepositoryInfo): BreadcrumbItem[] {
    return [
        { title: 'Projects', href: urls.projects() },
        { title: project.name, href: urls.project(project.slug) },
        { title: repository.name, href: urls.repository(project.slug, repository.slug) },
    ];
}

/** The name of a repository, and its pages. Without a tab, only the name. */
export function RepositoryTitle({
    project,
    repository,
    can,
    tab,
    children,
}: {
    project: ProjectInfo;
    repository: RepositoryInfo;
    can: Abilities;
    tab: string;
    children?: ReactNode;
}) {
    const { open_pulls } = usePage<SharedData & { open_pulls?: number }>().props;

    return (
        <>
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div className="min-w-0">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        <Link
                            href={can.read ? urls.project(project.slug) : urls.projectSettings(project.slug)}
                            className="text-muted-foreground font-normal hover:underline"
                        >
                            {project.name}
                        </Link>
                        <span className="text-muted-foreground font-normal"> / </span>
                        {repository.name}
                    </h1>
                    {repository.description && <p className="text-muted-foreground text-sm">{repository.description}</p>}
                </div>
                {children && <div className="flex flex-wrap items-center gap-2">{children}</div>}
            </div>
            <SectionTabs
                label={`Pages of ${repository.name}`}
                current={tab}
                tabs={[
                    ...(can.read
                        ? [
                              { title: 'Code', url: urls.repository(project.slug, repository.slug) },
                              { title: 'Pull requests', url: urls.pulls(project.slug, repository.slug), count: open_pulls },
                              { title: 'Pipelines', url: urls.pipelines(project.slug, repository.slug) },
                              { title: 'Deployments', url: urls.deployments(project.slug, repository.slug) },
                              { title: 'Security', url: urls.repositorySecurity(project.slug, repository.slug) },
                          ]
                        : []),
                    ...(can.manage ? [{ title: 'Integrations', url: urls.integrations(project.slug, repository.slug) }] : []),
                    ...(can.manage || can.own ? [{ title: 'Settings', url: urls.repositorySettings(project.slug, repository.slug) }] : []),
                ]}
            />
        </>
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

/** Commits, newest first, each with a link to what it changed. */
export function CommitList({
    commits,
    project,
    repository,
}: {
    commits: (Commit & { pipeline?: PipelineSummary | null })[];
    project: ProjectInfo;
    repository: RepositoryInfo;
}) {
    return (
        <ul className="divide-y">
            {commits.map((commit) => (
                <li key={commit.sha} className="flex flex-wrap items-center gap-x-4 gap-y-1 py-2.5 first:pt-0 last:pb-0">
                    <div className="min-w-0 flex-1 basis-60">
                        <Link
                            href={urls.commit(project.slug, repository.slug, commit.sha)}
                            className="block truncate text-sm font-medium underline-offset-4 hover:underline"
                        >
                            {commit.subject}
                        </Link>
                        <p className="text-muted-foreground text-xs">
                            {commit.author_name}, {timeAgo(commit.date)}
                        </p>
                    </div>
                    {commit.pipeline && (
                        <Link
                            href={urls.pipeline(project.slug, repository.slug, commit.pipeline.number)}
                            title={`Pipeline #${commit.pipeline.number}`}
                        >
                            <StatusIcon status={commit.pipeline.status} />
                        </Link>
                    )}
                    <span className="text-muted-foreground font-mono text-[13px]">{commit.short}</span>
                </li>
            ))}
        </ul>
    );
}

/** One line about the commit that last touched what is on screen. */
export function CommitBar({ commit, project, repository }: { commit: Commit | null; project: ProjectInfo; repository: RepositoryInfo }) {
    if (!commit) {
        return null;
    }

    return (
        <div className="bg-muted/50 flex flex-wrap items-center gap-x-3 gap-y-1 border-b px-4 py-2.5 text-sm">
            <span className="font-medium">{commit.author_name}</span>
            <Link
                href={urls.commit(project.slug, repository.slug, commit.sha)}
                className="min-w-0 flex-1 truncate underline-offset-4 hover:underline"
            >
                {commit.subject}
            </Link>
            <span className="text-muted-foreground font-mono text-[13px]">{commit.short}</span>
            <span className="text-muted-foreground">{timeAgo(commit.date)}</span>
        </div>
    );
}
