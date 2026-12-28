import { Note } from '@/components/notes';
import { isActive, StatusBadge, StatusIcon } from '@/components/pipeline';
import { repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { formatBytes, formatDate, formatDuration, plural, timeAgo, urls } from '@/lib/hub';
import { cn } from '@/lib/utils';
import { type PipelineJob, type PipelineRunDetail, type PipelineStep, type RepositoryPageProps, type TestResults } from '@/types/hub';
import { Head, Link, router } from '@inertiajs/react';
import { Ban, ChevronRight, Download, GitBranch, Package, RotateCcw, Tag, TriangleAlert } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

interface Props extends RepositoryPageProps {
    run: PipelineRunDetail;
}

/** A step has something to show once it started. */
const hasLog = (step: PipelineStep): boolean =>
    step.status === 'running' || step.status === 'passed' || step.status === 'failed' || step.duration !== null;

export default function PipelineShow({ project, repository, can, run }: Props) {
    const url = urls.pipeline(project.slug, repository.slug, run.number);
    const active = isActive(run.status);
    const [busy, setBusy] = useState(false);

    // While the run is going, the page follows it.
    useEffect(() => {
        if (!active) {
            return;
        }

        const timer = setInterval(() => router.reload({ only: ['run'] }), 2000);

        return () => clearInterval(timer);
    }, [active]);

    const post = (action: 'cancel' | 'rerun') => {
        setBusy(true);
        router.post(`${url}/${action}`, {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };

    const stages = run.jobs.reduce<{ name: string; jobs: PipelineJob[] }[]>((list, job) => {
        const last = list[list.length - 1];

        if (last && last.name === job.stage) {
            last.jobs.push(job);
        } else {
            list.push({ name: job.stage, jobs: [job] });
        }

        return list;
    }, []);

    return (
        <AppLayout
            breadcrumbs={[
                ...repositoryBreadcrumbs(project, repository),
                { title: 'Pipelines', href: urls.pipelines(project.slug, repository.slug) },
                { title: `#${run.number}`, href: url },
            ]}
        >
            <Head title={`Pipeline #${run.number} · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Pipelines" />

                <Card>
                    <CardHeader>
                        <div className="flex flex-wrap items-start justify-between gap-4">
                            <div className="grid min-w-0 gap-1.5">
                                <CardTitle className="flex flex-wrap items-center gap-3 text-xl">
                                    Pipeline #{run.number}
                                    <StatusBadge status={run.status} label={run.canceling ? 'Canceling' : run.invalid ? 'Invalid file' : undefined} />
                                </CardTitle>
                                <CardDescription className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                    <span className="text-foreground">{run.commit.subject || 'No commit message'}</span>
                                    <Link
                                        href={urls.tree(project.slug, repository.slug, run.commit.sha)}
                                        className="font-mono text-[13px] underline-offset-4 hover:underline"
                                    >
                                        {run.commit.short}
                                    </Link>
                                    <span className="flex items-center gap-1 font-mono text-[13px]">
                                        {run.ref_type === 'tag' ? (
                                            <Tag aria-label="Tag" className="size-3.5" />
                                        ) : (
                                            <GitBranch aria-label="Branch" className="size-3.5" />
                                        )}
                                        {run.ref}
                                    </span>
                                </CardDescription>
                                <p className="text-muted-foreground text-sm">
                                    {run.trigger}
                                    {run.by ? ` by ${run.by}` : run.commit.author ? ` by ${run.commit.author}` : ''} · {timeAgo(run.created_at)}
                                    {run.duration !== null && ` · ${formatDuration(run.duration)}`}
                                </p>
                            </div>
                            {can.write && (
                                <div className="flex flex-wrap gap-2">
                                    {active && !run.canceling && (
                                        <Button variant="outline" disabled={busy} onClick={() => post('cancel')}>
                                            <Ban />
                                            Cancel
                                        </Button>
                                    )}
                                    {!active && (
                                        <Button variant="outline" disabled={busy} onClick={() => post('rerun')}>
                                            <RotateCcw />
                                            Re-run
                                        </Button>
                                    )}
                                </div>
                            )}
                        </div>
                    </CardHeader>
                    {(run.error || run.stalled || run.warnings.length > 0 || run.deploy.length > 0 || stages.length > 0) && (
                        <CardContent className="grid gap-4">
                            {run.error && (
                                <Alert variant="destructive">
                                    <AlertTitle>{run.invalid ? 'The pipeline file cannot be run' : 'The pipeline did not run'}</AlertTitle>
                                    <AlertDescription>
                                        <ul className={cn('grid gap-1', run.error.includes(' ') && 'list-disc pl-4')}>
                                            {run.error.split('\n').map((line, index) => (
                                                <li key={index}>{line}</li>
                                            ))}
                                        </ul>
                                    </AlertDescription>
                                </Alert>
                            )}
                            {run.warnings.map((warning) => (
                                <p key={warning} className="text-muted-foreground flex items-start gap-2 text-sm">
                                    <TriangleAlert className="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400" aria-hidden />
                                    {warning}
                                </p>
                            ))}
                            {run.stalled && (
                                <Alert>
                                    <AlertTitle>Waiting for the runner</AlertTitle>
                                    <AlertDescription>
                                        The run is queued and nothing has taken it yet. If it stays like this, the runner of this server is busy or
                                        stopped: <span className="font-mono">sudo hub-admin pipelines status</span>.
                                    </AlertDescription>
                                </Alert>
                            )}
                            {stages.length > 0 && (
                                <ol className="flex flex-wrap gap-2">
                                    {stages.map((stage) => (
                                        <li key={stage.name} className="flex min-w-36 flex-1 items-start gap-2.5 rounded-md border px-3 py-2.5">
                                            <StatusIcon status={stageStatus(stage.jobs)} className="mt-0.5" />
                                            <div className="min-w-0">
                                                <p className="text-sm font-medium capitalize">{stage.name}</p>
                                                <p className="text-muted-foreground truncate text-xs">
                                                    {stage.jobs[0].steps
                                                        .filter((step) => !step.setup)
                                                        .map((step) => step.name)
                                                        .join(', ')}
                                                    {stageDuration(stage.jobs) !== null && ` · ${formatDuration(stageDuration(stage.jobs))}`}
                                                </p>
                                            </div>
                                        </li>
                                    ))}
                                </ol>
                            )}
                            {run.deploy.length > 0 && (
                                <p className="text-muted-foreground text-sm">
                                    The file also has a deploy section ({run.deploy.join(', ')}). It was read and checked, and nothing was deployed:
                                    deployments through Cipi are not built yet.
                                </p>
                            )}
                        </CardContent>
                    )}
                </Card>

                {(run.tests !== null || run.notes.length > 0) && <Results run={run} project={project.slug} repository={repository.slug} />}

                {run.artifacts.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Artifacts</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ul className="divide-y">
                                {run.artifacts.map((artifact) => (
                                    <li key={artifact.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 py-2.5 text-sm first:pt-0 last:pb-0">
                                        <Package className="text-muted-foreground size-4" aria-hidden />
                                        <span className="font-medium">
                                            {artifact.name}
                                            {artifact.php && <span className="text-muted-foreground font-normal"> · PHP {artifact.php}</span>}
                                        </span>
                                        <span className="text-muted-foreground">
                                            {formatBytes(artifact.size)}, until {formatDate(artifact.expires_at)}
                                        </span>
                                        <a
                                            href={urls.pipelineArtifact(project.slug, repository.slug, run.number, artifact.id)}
                                            className="ml-auto flex items-center gap-1.5 font-medium underline-offset-4 hover:underline"
                                        >
                                            <Download className="size-4" />
                                            {artifact.file}
                                        </a>
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}

                {run.jobs.length > 0 && (
                    <Card className="overflow-hidden">
                        <CardHeader>
                            <CardTitle className="text-base">Jobs</CardTitle>
                            <CardDescription>
                                Each job runs in a fresh container, one per stage and PHP version
                                {run.services.length > 0 && `, with ${run.services.join(' and ')} beside it`}
                                {run.secrets.length > 0 && `. Secrets: ${run.secrets.join(', ')}`}
                            </CardDescription>
                        </CardHeader>
                        <div className="divide-y border-t">
                            {run.jobs.map((job) => (
                                <Job
                                    key={job.id}
                                    job={job}
                                    alone={run.jobs.length === 1}
                                    logUrl={(step) => urls.pipelineLog(project.slug, repository.slug, run.number, step)}
                                />
                            ))}
                        </div>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}

/** How the tests went, and what the checks said about the code. */
function Results({ run, project, repository }: { run: PipelineRunDetail; project: string; repository: string }) {
    const [all, setAll] = useState(false);
    const shown = all ? run.notes : run.notes.slice(0, 10);

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">{run.tests ? testsTitle(run.tests) : 'What the checks say'}</CardTitle>
                {run.tests && (
                    <CardDescription>
                        {plural(run.tests.total, 'test', 'tests')} in{' '}
                        {run.tests.seconds < 10 ? `${run.tests.seconds.toFixed(1)} s` : formatDuration(Math.round(run.tests.seconds))}
                        {run.tests.skipped > 0 && `, ${run.tests.skipped} skipped`}
                    </CardDescription>
                )}
            </CardHeader>
            {run.notes.length > 0 && (
                <CardContent className="grid gap-4">
                    <ul className="divide-y">
                        {shown.map((note) => (
                            <li key={note.id} className="py-3 first:pt-0 last:pb-0">
                                <Note
                                    note={note}
                                    href={
                                        note.path
                                            ? urls.blob(project, repository, run.commit.sha, note.path) + (note.line ? `#L${note.line}` : '')
                                            : undefined
                                    }
                                />
                            </li>
                        ))}
                    </ul>
                    {shown.length < run.notes.length && (
                        <Button variant="outline" size="sm" className="justify-self-start" onClick={() => setAll(true)}>
                            Show all {run.notes.length}
                        </Button>
                    )}
                </CardContent>
            )}
        </Card>
    );
}

function testsTitle(tests: TestResults): string {
    return tests.failed === 0 ? 'Every test passed' : `${plural(tests.failed, 'test', 'tests')} failed`;
}

function stageStatus(jobs: PipelineJob[]): PipelineJob['status'] {
    for (const status of ['running', 'failed', 'canceled', 'pending', 'skipped'] as const) {
        if (jobs.some((job) => job.status === status)) {
            return status;
        }
    }

    return 'passed';
}

function stageDuration(jobs: PipelineJob[]): number | null {
    const durations = jobs.map((job) => job.duration).filter((duration): duration is number => duration !== null);

    return durations.length === 0 ? null : durations.reduce((sum, duration) => sum + duration, 0);
}

function Job({ job, alone, logUrl }: { job: PipelineJob; alone: boolean; logUrl: (step: number) => string }) {
    // Open by itself when it is the one to look at; after a click, the choice is the reader's.
    const [chosen, setChosen] = useState<boolean | null>(null);
    const open = chosen ?? (alone || job.status === 'running' || job.status === 'failed');

    return (
        <section>
            <button
                type="button"
                aria-expanded={open}
                onClick={() => setChosen(!open)}
                className="hover:bg-muted/50 flex w-full items-center gap-3 px-6 py-3 text-left text-sm"
            >
                <ChevronRight className={cn('text-muted-foreground size-4 shrink-0 transition-transform', open && 'rotate-90')} />
                <StatusIcon status={job.status} />
                <span className="font-medium">
                    {job.stage} <span className="text-muted-foreground font-normal">· PHP {job.php}</span>
                </span>
                <span className="text-muted-foreground ml-auto tabular-nums">{formatDuration(job.duration)}</span>
            </button>
            {open && (
                <ol className="pb-2">
                    {job.steps.map((step) => (
                        <Step key={step.id} step={step} url={logUrl(step.id)} />
                    ))}
                </ol>
            )}
        </section>
    );
}

function Step({ step, url }: { step: PipelineStep; url: string }) {
    const [chosen, setChosen] = useState<boolean | null>(null);
    const available = hasLog(step);
    const open = available && (chosen ?? (step.status === 'running' || step.status === 'failed'));

    return (
        <li>
            <button
                type="button"
                aria-expanded={open}
                disabled={!available}
                onClick={() => setChosen(!open)}
                className={cn(
                    'flex w-full items-center gap-3 py-1.5 pr-6 pl-13 text-left text-sm',
                    available ? 'hover:bg-muted/50' : 'cursor-default',
                )}
            >
                <ChevronRight
                    className={cn('text-muted-foreground size-3.5 shrink-0 transition-transform', open && 'rotate-90', !available && 'invisible')}
                />
                <StatusIcon status={step.status} className="size-3.5" />
                <span className={cn('shrink-0', !available && 'text-muted-foreground')}>{step.name}</span>
                {!step.setup && step.command !== step.name && (
                    <span className="text-muted-foreground min-w-0 truncate font-mono text-xs">{step.command.split('\n')[0]}</span>
                )}
                {step.status === 'failed' && step.exit_code !== null && (
                    <span className="text-muted-foreground shrink-0 text-xs">exit {step.exit_code}</span>
                )}
                {step.tests && (
                    <span className="text-muted-foreground shrink-0 text-xs">
                        {step.tests.failed > 0
                            ? `${step.tests.failed} of ${step.tests.total} tests failed`
                            : plural(step.tests.total, 'test', 'tests')}
                    </span>
                )}
                <span className="text-muted-foreground ml-auto shrink-0 text-xs tabular-nums">{formatDuration(step.duration)}</span>
            </button>
            {open && <StepLog step={step} url={url} />}
        </li>
    );
}

/** What a step printed. It is fetched when the step is opened, and again every two seconds while the step runs. */
function StepLog({ step, url }: { step: PipelineStep; url: string }) {
    const [data, setData] = useState<{ log: string; cut: boolean } | null>(null);
    const [failed, setFailed] = useState(false);
    const box = useRef<HTMLPreElement>(null);
    const running = step.status === 'running';

    useEffect(() => {
        let stopped = false;

        const load = () =>
            fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then((response) => (response.ok ? response.json() : Promise.reject(new Error(String(response.status)))))
                .then((body: { log: string; cut: boolean }) => {
                    if (!stopped) {
                        setData(body);
                        setFailed(false);
                    }
                })
                .catch(() => !stopped && setFailed(true));

        load();

        const timer = running ? setInterval(load, 2000) : undefined;

        return () => {
            stopped = true;
            clearInterval(timer);
        };
    }, [url, running, step.status]);

    // Follow the end of the log while it grows.
    useEffect(() => {
        if (running && box.current) {
            box.current.scrollTop = box.current.scrollHeight;
        }
    }, [data, running]);

    return (
        <div className="mr-6 mb-2 ml-13 overflow-hidden rounded-md border bg-zinc-950 text-zinc-100">
            <div className="flex items-center gap-3 border-b border-white/10 px-4 py-2 text-xs text-zinc-400">
                <span className="min-w-0 flex-1 truncate font-mono">{step.setup ? 'Hub' : `$ ${step.command.split('\n')[0]}`}</span>
                <a href={`${url}?download=1`} className="flex shrink-0 items-center gap-1 hover:text-zinc-100">
                    <Download className="size-3.5" />
                    Log
                </a>
            </div>
            <pre ref={box} tabIndex={0} className="max-h-[32rem] overflow-auto px-4 py-3 font-mono text-[13px] leading-5 whitespace-pre-wrap">
                {data?.cut && <span className="text-zinc-500">… the beginning is in the downloaded log{'\n'}</span>}
                {data === null ? (
                    <span className="text-zinc-500">{failed ? 'The log could not be loaded.' : 'Loading…'}</span>
                ) : data.log === '' ? (
                    <span className="text-zinc-500">{running ? 'Nothing printed yet.' : 'This step printed nothing.'}</span>
                ) : (
                    data.log
                )}
            </pre>
        </div>
    );
}
