import { DiffView } from '@/components/diff';
import { PipelineLink } from '@/components/pull-request';
import { repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime, timeAgo, urls } from '@/lib/hub';
import { type Commit, type Diff, type PipelineSummary, type RepositoryPageProps } from '@/types/hub';
import { Head, Link } from '@inertiajs/react';

interface Props extends RepositoryPageProps {
    commit: Commit;
    message: string;
    diff: Diff;
    only: string | null;
    pipeline: PipelineSummary | null;
}

export default function RepositoryCommit({ project, repository, can, commit, message, diff, only, pipeline }: Props) {
    const url = urls.commit(project.slug, repository.slug, commit.sha);
    const [subject, ...rest] = message.split('\n');
    const body = rest.join('\n').trim();

    return (
        <AppLayout breadcrumbs={[...repositoryBreadcrumbs(project, repository), { title: commit.short, href: url }]}>
            <Head title={`${commit.subject} · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Code" />
                <Card>
                    <CardContent className="grid gap-3 pt-6">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <h2 className="min-w-0 text-lg font-semibold tracking-tight break-words">{subject}</h2>
                            <Button variant="outline" size="sm" asChild>
                                <Link href={urls.tree(project.slug, repository.slug, commit.sha)}>The code at this commit</Link>
                            </Button>
                        </div>
                        {body && <pre className="font-sans text-sm break-words whitespace-pre-wrap">{body}</pre>}
                        <p className="text-muted-foreground flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                            <span className="text-foreground font-medium">{commit.author_name}</span>
                            <span title={formatDateTime(commit.date)}>{timeAgo(commit.date)}</span>
                            <span className="font-mono text-[13px] break-all">{commit.sha}</span>
                            <PipelineLink run={pipeline} project={project.slug} repository={repository.slug} text />
                        </p>
                    </CardContent>
                </Card>
                <DiffView diff={diff} only={only} baseUrl={url} />
            </div>
        </AppLayout>
    );
}
