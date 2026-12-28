import { Decision, DeploymentBadge, StepIcon, whoDeployed } from '@/components/deployment';
import InputError from '@/components/input-error';
import { repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime, formatDuration, timeAgo, urls } from '@/lib/hub';
import { type DeploymentDetail, type DeploymentStep, type RepositoryPageProps } from '@/types/hub';
import { Head, Link, router, usePage, usePoll } from '@inertiajs/react';
import { ArrowUpRight, Ban, ChevronRight, RotateCcw } from 'lucide-react';
import { useEffect } from 'react';

interface Props extends RepositoryPageProps {
    deployment: DeploymentDetail;
}

export default function ShowDeployment({ project, repository, can, deployment }: Props) {
    const { errors } = usePage().props;
    const list = urls.deployments(project.slug, repository.slug);
    const base = urls.repository(project.slug, repository.slug);
    const url = `${list}/${deployment.number}`;
    const approved = deployment.steps.some((step) => step.key === 'approval' && step.state === 'done');
    const { start, stop } = usePoll(3000, { only: ['deployment'] }, { autoStart: false });

    useEffect(() => {
        if (deployment.over) {
            stop();
        } else {
            start();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [deployment.over]);

    return (
        <AppLayout
            breadcrumbs={[
                ...repositoryBreadcrumbs(project, repository),
                { title: 'Deployments', href: list },
                { title: `#${deployment.number}`, href: url },
            ]}
        >
            <Head title={`Deployment #${deployment.number} · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Deployments" />

                <Card>
                    <CardHeader>
                        <div className="flex flex-wrap items-start justify-between gap-4">
                            <div className="grid min-w-0 gap-1.5">
                                <CardTitle className="flex flex-wrap items-center gap-3 text-xl">
                                    {deployment.kind === 'rollback' ? 'Rollback' : 'Deployment'} #{deployment.number} to {deployment.environment}
                                    <DeploymentBadge deployment={deployment} />
                                </CardTitle>
                                <CardDescription className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                    <span className="text-foreground">{deployment.commit.subject || 'No commit message'}</span>
                                    <Link
                                        href={urls.commit(project.slug, repository.slug, deployment.commit.sha)}
                                        className="font-mono text-[13px] underline-offset-4 hover:underline"
                                    >
                                        {deployment.commit.short}
                                    </Link>
                                    {deployment.pull && (
                                        <Link href={`${base}/pulls/${deployment.pull.number}`} className="underline-offset-4 hover:underline">
                                            #{deployment.pull.number} {deployment.pull.title}
                                        </Link>
                                    )}
                                </CardDescription>
                                <p className="text-muted-foreground text-sm">
                                    {whoDeployed(deployment)} · {timeAgo(deployment.created_at)}
                                    {deployment.duration !== null && ` · ${formatDuration(deployment.duration)}`} · {deployment.server}
                                    {deployment.app && `, ${deployment.app}`}
                                </p>
                            </div>
                            <div className="flex flex-wrap gap-2">
                                {deployment.site && deployment.status === 'succeeded' && (
                                    <Button variant="outline" asChild>
                                        <a href={deployment.site} rel="noreferrer">
                                            Open the site
                                            <ArrowUpRight />
                                        </a>
                                    </Button>
                                )}
                                {can.write && deployment.cancelable && (
                                    <Button variant="outline" onClick={() => router.post(`${url}/cancel`, {}, { preserveScroll: true })}>
                                        <Ban />
                                        Cancel
                                    </Button>
                                )}
                                {can.write && deployment.over && deployment.kind === 'deploy' && deployment.pull === null && (
                                    <Button
                                        variant="outline"
                                        onClick={() => router.post(list, { environment: deployment.environment, ref: deployment.commit.sha })}
                                    >
                                        <RotateCcw />
                                        Deploy it again
                                    </Button>
                                )}
                            </div>
                        </div>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        <InputError message={errors.ref ?? errors.environment} />
                        {deployment.status === 'waiting' && <Decision deployment={deployment} base={base} canDecide={can.manage} />}
                        {deployment.paused && (
                            <Alert>
                                <AlertTitle>{deployment.environment} is paused</AlertTitle>
                                <AlertDescription>It goes when somebody lets releases go again, unless a newer one takes its place.</AlertDescription>
                            </Alert>
                        )}
                        {deployment.error && (
                            <Alert
                                variant={
                                    ['failed', 'rolled_back', 'blocked'].includes(deployment.status) && deployment.error ? 'destructive' : 'default'
                                }
                            >
                                <AlertDescription className="break-words">{deployment.error}</AlertDescription>
                            </Alert>
                        )}
                        <ol className="grid gap-1">
                            {deployment.steps.map((step) => (
                                <Step
                                    key={step.key}
                                    step={step}
                                    waits={step.key === 'approval' && deployment.status === 'waiting'}
                                    by={
                                        step.key === 'approval' &&
                                        deployment.decided_by &&
                                        (step.state === 'done' || deployment.status === 'rejected')
                                            ? `${deployment.status === 'rejected' ? 'Rejected' : 'Approved'} by ${deployment.decided_by}, ${formatDateTime(deployment.decided_at!)}`
                                            : null
                                    }
                                />
                            ))}
                        </ol>
                        {deployment.status === 'canceled' && deployment.decided_by && !approved && (
                            <p className="text-muted-foreground text-sm">Canceled by {deployment.decided_by}.</p>
                        )}
                        {deployment.note && <p className="text-muted-foreground text-sm">“{deployment.note}”</p>}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}

function Step({ step, waits, by }: { step: DeploymentStep; waits: boolean; by: string | null }) {
    const text = by ?? step.text;
    // Under a second there is nothing to say about how long it took
    const took = step.until === null || step.until - step.at < 1 || step.key === 'approval' ? null : formatDuration(step.until - step.at);
    const line = (
        <>
            <StepIcon step={step} waits={waits} />
            <span className="min-w-0 flex-1">
                <span className="font-medium">{step.label}</span>
                {text && <span className="text-muted-foreground block text-xs break-words">{text}</span>}
            </span>
            {took && <span className="text-muted-foreground text-xs tabular-nums">{took}</span>}
        </>
    );

    if (!step.log) {
        return <li className="flex items-start gap-3 rounded-md px-1 py-2 text-sm">{line}</li>;
    }

    return (
        <li className="text-sm">
            <details open={step.state === 'failed'} className="group">
                <summary className="hover:bg-muted/50 flex cursor-pointer items-start gap-3 rounded-md px-1 py-2">
                    {line}
                    <ChevronRight aria-hidden className="text-muted-foreground mt-0.5 size-4 shrink-0 transition-transform group-open:rotate-90" />
                </summary>
                <pre
                    tabIndex={0}
                    className="mt-1 mb-2 max-h-[32rem] overflow-auto rounded-md bg-zinc-950 px-4 py-3 font-mono text-[13px] leading-5 whitespace-pre-wrap text-zinc-100"
                >
                    {step.log}
                </pre>
            </details>
        </li>
    );
}
