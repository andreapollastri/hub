import { CommitList, repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { urls } from '@/lib/hub';
import { type Commit, type PipelineSummary, type RepositoryPageProps } from '@/types/hub';
import { Head, Link, router } from '@inertiajs/react';
import { GitBranch } from 'lucide-react';

interface Props extends RepositoryPageProps {
    branches: string[];
    revision: string;
    commits: (Commit & { pipeline: PipelineSummary | null })[];
    page: number;
    more: boolean;
}

export default function RepositoryCommits({ project, repository, can, branches, revision, commits, page, more }: Props) {
    const url = urls.commits(project.slug, repository.slug, revision);
    const options = branches.includes(revision) ? branches : [revision, ...branches];

    return (
        <AppLayout breadcrumbs={[...repositoryBreadcrumbs(project, repository), { title: 'Commits', href: url }]}>
            <Head title={`Commits of ${revision} · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Code" />
                <Select value={revision} onValueChange={(value) => router.visit(urls.commits(project.slug, repository.slug, value))}>
                    <SelectTrigger className="w-auto max-w-64 gap-2 self-start" aria-label="Branch">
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
                <Card>
                    <CardContent className="pt-6">
                        <CommitList commits={commits} project={project} repository={repository} />
                    </CardContent>
                </Card>
                {(page > 1 || more) && (
                    <div className="flex justify-between gap-2">
                        <Button variant="outline" size="sm" disabled={page === 1} asChild={page > 1}>
                            {page > 1 ? <Link href={`${url}?page=${page - 1}`}>Newer</Link> : 'Newer'}
                        </Button>
                        <Button variant="outline" size="sm" disabled={!more} asChild={more}>
                            {more ? <Link href={`${url}?page=${page + 1}`}>Older</Link> : 'Older'}
                        </Button>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
