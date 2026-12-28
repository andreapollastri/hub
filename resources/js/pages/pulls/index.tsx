import { PipelineLink, PullIcon } from '@/components/pull-request';
import { repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { timeAgo, urls } from '@/lib/hub';
import { cn } from '@/lib/utils';
import { type PipelineSummary, type PullStatus, type PullSummary, type RepositoryPageProps } from '@/types/hub';
import { Head, Link } from '@inertiajs/react';
import { GitPullRequest, Plus } from 'lucide-react';

interface Props extends RepositoryPageProps {
    status: PullStatus;
    counts: Record<PullStatus, number>;
    pulls: (PullSummary & { pipeline: PipelineSummary | null })[];
    older: string | null;
    newer: string | null;
}

const TITLES: Record<PullStatus, string> = { open: 'Open', merged: 'Merged', closed: 'Closed' };

export default function PullRequests({ project, repository, can, status, counts, pulls, older, newer }: Props) {
    const base = urls.pulls(project.slug, repository.slug);

    return (
        <AppLayout breadcrumbs={[...repositoryBreadcrumbs(project, repository), { title: 'Pull requests', href: base }]}>
            <Head title={`Pull requests · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Pull requests">
                    {can.write && (
                        <Button asChild>
                            <Link href={`${base}/new`}>
                                <Plus />
                                New pull request
                            </Link>
                        </Button>
                    )}
                </RepositoryTitle>

                <div className="bg-muted flex w-fit rounded-md p-1">
                    {(Object.keys(TITLES) as PullStatus[]).map((one) => (
                        <Link
                            key={one}
                            href={`${base}?status=${one}`}
                            aria-current={one === status ? 'page' : undefined}
                            className={cn(
                                'rounded-sm px-3 py-1 text-sm',
                                one === status ? 'bg-background font-medium shadow-xs' : 'text-muted-foreground',
                            )}
                        >
                            {TITLES[one]} <span className="text-muted-foreground tabular-nums">{counts[one]}</span>
                        </Link>
                    ))}
                </div>

                {pulls.length === 0 ? (
                    <Card className="items-center gap-3 p-10 text-center">
                        <GitPullRequest className="text-muted-foreground mx-auto size-6" />
                        <p className="text-sm font-medium">No {TITLES[status].toLowerCase()} pull requests</p>
                        <p className="text-muted-foreground mx-auto max-w-md text-sm">
                            Push a branch, and propose it for {repository.default_branch}: the others see what changes, talk about it line by line,
                            and merge it.
                        </p>
                    </Card>
                ) : (
                    <Card className="py-0">
                        <ul className="divide-y">
                            {pulls.map((pull) => (
                                <li key={pull.number} className="flex items-start gap-3 px-4 py-3">
                                    <span className="mt-1">
                                        <PullIcon status={pull.status} draft={pull.draft} />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <Link href={`${base}/${pull.number}`} className="font-medium underline-offset-4 hover:underline">
                                            {pull.title}
                                        </Link>
                                        {pull.draft && (
                                            <Badge variant="outline" className="ml-2">
                                                Draft
                                            </Badge>
                                        )}
                                        <p className="text-muted-foreground text-xs">
                                            #{pull.number} by {pull.author ?? 'a deleted account'},{' '}
                                            {pull.finished_at ? `${pull.status} ${timeAgo(pull.finished_at)}` : timeAgo(pull.created_at)} ·{' '}
                                            <span className="font-mono">
                                                {pull.source} → {pull.target}
                                            </span>
                                        </p>
                                    </div>
                                    <span className="mt-1">
                                        <PipelineLink run={pull.pipeline} project={project.slug} repository={repository.slug} />
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </Card>
                )}

                {(newer || older) && (
                    <div className="flex justify-between gap-2">
                        <Button variant="outline" size="sm" disabled={!newer} asChild={!!newer}>
                            {newer ? <Link href={newer}>Newer</Link> : 'Newer'}
                        </Button>
                        <Button variant="outline" size="sm" disabled={!older} asChild={!!older}>
                            {older ? <Link href={older}>Older</Link> : 'Older'}
                        </Button>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
