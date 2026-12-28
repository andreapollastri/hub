import { CodeBlock } from '@/components/code-block';
import InputError from '@/components/input-error';
import { isActive, StatusBadge } from '@/components/pipeline';
import { repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime, formatDuration, timeAgo, urls } from '@/lib/hub';
import { type PipelineRunSummary, type PipelineSchedule, type RepositoryPageProps } from '@/types/hub';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { CalendarClock, GitBranch, Play, Tag } from 'lucide-react';
import { useEffect, type FormEventHandler } from 'react';

interface Props extends RepositoryPageProps {
    enabled: boolean;
    file: string;
    has_file: boolean;
    branches: string[];
    default_branch: string | null;
    schedules: PipelineSchedule[];
    runs: PipelineRunSummary[];
}

const example = `php: 8.4

stages:
  build:
    - composer
    - npm: build
  test:
    - pest
  quality:
    - phpstan: { level: 8 }
    - pint
`;

export default function PipelinesIndex({ project, repository, can, enabled, file, has_file, branches, default_branch, schedules, runs }: Props) {
    const form = useForm({ branch: default_branch ?? '' });
    const active = runs.some((run) => isActive(run.status));

    // While something runs, the list keeps itself up to date.
    useEffect(() => {
        if (!active) {
            return;
        }

        const timer = setInterval(() => router.reload({ only: ['runs'] }), 3000);

        return () => clearInterval(timer);
    }, [active]);

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(urls.pipelines(project.slug, repository.slug));
    };

    return (
        <AppLayout
            breadcrumbs={[...repositoryBreadcrumbs(project, repository), { title: 'Pipelines', href: urls.pipelines(project.slug, repository.slug) }]}
        >
            <Head title={`Pipelines · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Pipelines">
                    {enabled && can.write && branches.length > 0 && (
                        <Dialog>
                            <DialogTrigger asChild>
                                <Button>
                                    <Play />
                                    Run pipeline
                                </Button>
                            </DialogTrigger>
                            <DialogContent>
                                <form onSubmit={submit} className="grid gap-4">
                                    <DialogHeader>
                                        <DialogTitle>Run pipeline</DialogTitle>
                                        <DialogDescription>
                                            The <span className="font-mono">{file}</span> of the last commit of the branch is run.
                                        </DialogDescription>
                                    </DialogHeader>
                                    <div className="grid gap-2">
                                        <Label htmlFor="pipeline-branch">Branch</Label>
                                        <Select value={form.data.branch} onValueChange={(value) => form.setData('branch', value)}>
                                            <SelectTrigger id="pipeline-branch">
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {branches.map((branch) => (
                                                    <SelectItem key={branch} value={branch}>
                                                        {branch}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                        <InputError message={form.errors.branch} />
                                    </div>
                                    <DialogFooter>
                                        <Button type="submit" disabled={form.processing}>
                                            Run
                                        </Button>
                                    </DialogFooter>
                                </form>
                            </DialogContent>
                        </Dialog>
                    )}
                </RepositoryTitle>

                {!enabled && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Pipelines are not enabled on this server</CardTitle>
                            <CardDescription>
                                A pipeline runs the code of a repository, in Docker containers. Whoever looks after the server turns them on:
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-3">
                            <div className="bg-muted rounded-md">
                                <CodeBlock numbers={false} language="bash" code="sudo hub-admin pipelines enable" />
                            </div>
                            <DocsLink />
                        </CardContent>
                    </Card>
                )}

                {enabled && runs.length === 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">{has_file ? 'No pipeline has run yet' : `This repository has no ${file}`}</CardTitle>
                            <CardDescription>
                                {has_file ? (
                                    <>
                                        The next push runs <span className="font-mono">{file}</span>
                                        {can.write ? ', or run it now with the button above.' : '.'}
                                    </>
                                ) : (
                                    <>
                                        Add a file named <span className="font-mono">{file}</span> at the root of the repository and push it: every
                                        push then runs its stages, one after the other. For example:
                                    </>
                                )}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-3">
                            {!has_file && (
                                <div className="bg-muted rounded-md">
                                    <CodeBlock numbers={false} language="yaml" code={example} />
                                </div>
                            )}
                            <DocsLink />
                        </CardContent>
                    </Card>
                )}

                {enabled && schedules.length > 0 && (
                    <ul className="text-muted-foreground grid gap-1 text-sm">
                        {schedules.map((schedule, i) => (
                            <li key={i} className="flex flex-wrap items-center gap-x-2">
                                <CalendarClock className="size-4" aria-hidden />
                                Next scheduled run of <span className="text-foreground font-mono text-[13px]">{schedule.branch}</span>
                                <span>
                                    {formatDateTime(schedule.next_at)} (<span className="font-mono text-[13px]">{schedule.cron}</span>,{' '}
                                    {schedule.timezone})
                                </span>
                            </li>
                        ))}
                    </ul>
                )}

                {runs.length > 0 && (
                    <Card className="overflow-hidden">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Run</TableHead>
                                    <TableHead>Status</TableHead>
                                    <TableHead>Commit</TableHead>
                                    <TableHead>Branch</TableHead>
                                    <TableHead>Trigger</TableHead>
                                    <TableHead>Duration</TableHead>
                                    <TableHead className="text-right">Started</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {runs.map((run) => (
                                    <TableRow key={run.number}>
                                        <TableCell>
                                            <Link
                                                href={urls.pipeline(project.slug, repository.slug, run.number)}
                                                className="font-mono text-[13px] font-medium underline-offset-4 hover:underline"
                                            >
                                                #{run.number}
                                            </Link>
                                        </TableCell>
                                        <TableCell>
                                            <StatusBadge
                                                status={run.status}
                                                label={run.canceling ? 'Canceling' : run.invalid ? `Invalid ${file}` : undefined}
                                            />
                                        </TableCell>
                                        <TableCell className="max-w-0 min-w-40">
                                            <Link
                                                href={urls.pipeline(project.slug, repository.slug, run.number)}
                                                className="block truncate hover:underline"
                                            >
                                                {run.commit.subject || run.commit.short}
                                            </Link>
                                        </TableCell>
                                        <TableCell>
                                            <span className="flex items-center gap-1.5 font-mono text-[13px] whitespace-nowrap">
                                                {run.ref_type === 'tag' ? (
                                                    <Tag aria-label="Tag" className="text-muted-foreground size-3.5" />
                                                ) : (
                                                    <GitBranch aria-label="Branch" className="text-muted-foreground size-3.5" />
                                                )}
                                                {run.ref}
                                            </span>
                                        </TableCell>
                                        <TableCell className="text-muted-foreground whitespace-nowrap">{run.trigger}</TableCell>
                                        <TableCell className="text-muted-foreground whitespace-nowrap tabular-nums">
                                            {formatDuration(run.duration)}
                                        </TableCell>
                                        <TableCell className="text-muted-foreground text-right whitespace-nowrap">
                                            {timeAgo(run.created_at)}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}

function DocsLink() {
    return (
        <p className="text-muted-foreground text-sm">
            The steps, the services and the secrets are in the{' '}
            <a href={urls.docs('pipelines')} target="_blank" rel="noreferrer" className="text-foreground font-medium underline underline-offset-4">
                documentation
            </a>
            .
        </p>
    );
}
