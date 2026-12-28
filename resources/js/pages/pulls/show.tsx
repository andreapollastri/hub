import { DeploymentBadge } from '@/components/deployment';
import { DiffLines, DiffStat, DiffView } from '@/components/diff';
import InputError from '@/components/input-error';
import { Note } from '@/components/notes';
import { isActive, StatusIcon } from '@/components/pipeline';
import { CommentForm, PipelineLink, Prose, PullBadge, Thread } from '@/components/pull-request';
import { CommitList, repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { SectionTabs } from '@/components/section-tabs';
import { Finding } from '@/components/security';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime, plural, timeAgo, urls } from '@/lib/hub';
import { cn } from '@/lib/utils';
import {
    type CodeNote,
    type Commit,
    type Diff,
    type DiffSide,
    type PipelineSummary,
    type PreviewInfo,
    type PullInfo,
    type PullMerge,
    type PullReviewer,
    type PullThread,
    type PullTimelineItem,
    type RepositoryPageProps,
} from '@/types/hub';
import { Head, Link, router, useForm, usePage, usePoll } from '@inertiajs/react';
import { ArrowUpRight, Check, CircleDashed, GitCommitHorizontal, GitMerge, MessageSquare, X } from 'lucide-react';
import { useEffect, useState, type FormEventHandler, type ReactNode } from 'react';

interface Props extends RepositoryPageProps {
    tab: 'conversation' | 'commits' | 'changes';
    pull: PullInfo;
    pipeline: PipelineSummary | null;
    preview: PreviewInfo | null;
    may: { edit: boolean; review: boolean };
    timeline?: PullTimelineItem[];
    merge?: PullMerge;
    reviewers?: PullReviewer[];
    people?: { id: number; name: string }[];
    branches?: string[];
    commits?: Commit[];
    diff?: Diff;
    only?: string | null;
    threads?: PullThread[];
    notes?: CodeNote[];
}

export default function PullRequestPage(props: Props) {
    const { project, repository, can, tab, pull, pipeline, preview, may } = props;
    const list = urls.pulls(project.slug, repository.slug);
    const base = `${list}/${pull.number}`;
    const problems = usePage().props.errors as Record<string, string>;
    const running =
        (pipeline !== null && isActive(pipeline.status)) ||
        ['checking', 'queued', 'running'].includes(preview?.latest?.status ?? '') ||
        (pull.status === 'open' && props.merge?.findings === null);
    const { start, stop } = usePoll(4000, { only: ['pipeline', 'preview', 'merge'] }, { autoStart: false });

    useEffect(() => {
        if (running && tab === 'conversation') {
            start();
        }

        return stop;
    }, [running, tab]); // eslint-disable-line react-hooks/exhaustive-deps

    return (
        <AppLayout
            breadcrumbs={[
                ...repositoryBreadcrumbs(project, repository),
                { title: 'Pull requests', href: list },
                { title: `#${pull.number}`, href: base },
            ]}
        >
            <Head title={`${pull.title} · #${pull.number}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Pull requests" />

                <div className="grid gap-2">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <h2 className="min-w-0 text-xl font-semibold tracking-tight">
                            {pull.title} <span className="text-muted-foreground font-normal">#{pull.number}</span>
                        </h2>
                        {may.edit && <EditDialog pull={pull} base={base} branches={props.branches ?? []} />}
                    </div>
                    <p className="text-muted-foreground flex flex-wrap items-center gap-x-2 gap-y-1 text-sm">
                        <PullBadge status={pull.status} draft={pull.draft} />
                        <span>
                            {pull.author ?? 'A deleted account'} wants to bring {plural(pull.commits, 'commit', 'commits')} into
                        </span>
                        <Badge variant="secondary" className="font-mono font-normal">
                            {pull.target}
                        </Badge>
                        from
                        <Badge variant="secondary" className="font-mono font-normal">
                            {pull.source}
                        </Badge>
                    </p>
                </div>

                <SectionTabs
                    label="Pages of the pull request"
                    current={{ conversation: 'Conversation', commits: 'Commits', changes: 'Changes' }[tab]}
                    tabs={[
                        { title: 'Conversation', url: base, count: pull.comments_count },
                        { title: 'Commits', url: `${base}/commits`, count: pull.commits },
                        { title: 'Changes', url: `${base}/changes`, count: pull.files_count },
                    ]}
                />
                <InputError message={problems.pull_request} />

                {tab === 'conversation' && <Conversation {...props} base={base} />}
                {tab === 'commits' && (
                    <Card>
                        <CardContent className="pt-6">
                            <CommitList commits={props.commits!} project={project} repository={repository} />
                        </CardContent>
                    </Card>
                )}
                {tab === 'changes' && <Changes {...props} base={base} />}
            </div>
        </AppLayout>
    );
}

const VERDICT = {
    approved: { icon: Check, tone: 'text-emerald-600 dark:text-emerald-400', text: 'approved' },
    changes: { icon: X, tone: 'text-red-600 dark:text-red-400', text: 'asked for changes' },
    comment: { icon: MessageSquare, tone: 'text-muted-foreground', text: 'left a review' },
};

function eventText(type: string, details: Record<string, unknown>): ReactNode {
    const code = (value: unknown) => <span className="font-mono text-[13px]">{String(value)}</span>;

    switch (type) {
        case 'opened':
            return `opened it with ${plural(Number(details.commits), 'commit', 'commits')}`;
        case 'pushed':
            return `pushed ${plural(Number(details.commits), 'commit', 'commits')}`;
        case 'rewritten':
            return 'rewrote the branch with a force-push';
        case 'renamed':
            return `changed the title from “${details.from}”`;
        case 'retargeted':
            return (
                <>
                    changed the target from {code(details.from)} to {code(details.to)}
                </>
            );
        case 'drafted':
            return 'made it a draft';
        case 'ready':
            return 'says it is ready';
        case 'asked':
            return `asked ${(details.people as string[]).join(', ')} to look at it`;
        case 'closed':
            return 'closed it';
        case 'reopened':
            return 'opened it again';
        case 'branch_deleted':
            return <>deleted {code(details.branch)}, which closed it</>;
        case 'branch_removed':
            return <>deleted the branch {code(details.branch)}</>;
        case 'emptied':
            return 'left nothing to merge in the branch, which closed it';
        case 'merged':
            return details.method === 'push'
                ? 'pushed its commits to the target, which merged it'
                : details.method === 'squash'
                  ? 'merged it as one commit'
                  : 'merged it';
        default:
            return type;
    }
}

function Conversation({
    project,
    repository,
    can,
    pull,
    pipeline,
    preview,
    may,
    timeline,
    merge,
    reviewers,
    people,
    base,
}: Props & { base: string }) {
    return (
        <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_18rem]">
            <div className="grid min-w-0 gap-4">
                <Card>
                    <CardContent className="pt-6">
                        {pull.description_html ? (
                            <Prose html={pull.description_html} />
                        ) : (
                            <p className="text-muted-foreground text-sm">No description.</p>
                        )}
                    </CardContent>
                </Card>

                {timeline!.map((item) =>
                    item.kind === 'thread' ? (
                        <Thread key={item.id} thread={item.thread} base={base}>
                            {item.thread.path && <ThreadPlace thread={item.thread} base={base} />}
                        </Thread>
                    ) : item.kind === 'review' ? (
                        <ReviewItem key={item.id} item={item} />
                    ) : (
                        <p key={item.id} className="text-muted-foreground flex items-start gap-2 px-1 text-sm">
                            {item.type === 'merged' ? (
                                <GitMerge className="mt-0.5 size-4 shrink-0 text-violet-600 dark:text-violet-400" />
                            ) : (
                                <GitCommitHorizontal className="mt-0.5 size-4 shrink-0" />
                            )}
                            <span className="min-w-0 break-words">
                                <span className="text-foreground font-medium">{item.by ?? 'Hub'}</span> {eventText(item.type, item.details)}{' '}
                                <span title={formatDateTime(item.at)}>{timeAgo(item.at)}</span>
                            </span>
                        </p>
                    ),
                )}

                <MergeBox project={project} repository={repository} can={can} pull={pull} pipeline={pipeline} merge={merge!} may={may} base={base} />

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Say something</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <CommentForm url={`${base}/comments`} label="Your comment" button="Comment" />
                    </CardContent>
                </Card>
            </div>

            <aside className="grid gap-6 text-sm lg:order-none">
                <Reviewers pull={pull} reviewers={reviewers!} people={people!} base={base} can={can.write} />
                <div className="grid gap-2">
                    <h3 className="font-medium">Pipeline</h3>
                    {pipeline ? (
                        <PipelineLink run={pipeline} project={project.slug} repository={repository.slug} text />
                    ) : (
                        <p className="text-muted-foreground">None for the last commit.</p>
                    )}
                    {pipeline?.notes ? (
                        <Link href={`${base}/changes`} className="underline-offset-4 hover:underline">
                            {plural(pipeline.notes, 'remark about the code', 'remarks about the code')}
                        </Link>
                    ) : null}
                </div>
                {preview && (
                    <div className="grid gap-2">
                        <h3 className="font-medium">Preview</h3>
                        {preview.url && (
                            <a href={preview.url} rel="noreferrer" className="flex min-w-0 items-center gap-1 underline-offset-4 hover:underline">
                                <span className="truncate">{preview.url.replace('https://', '')}</span>
                                <ArrowUpRight aria-hidden className="size-3.5 shrink-0" />
                            </a>
                        )}
                        {preview.url && !preview.current && (
                            <p className="text-muted-foreground text-xs">Still {preview.commit}, not the last commit.</p>
                        )}
                        {preview.latest && !(preview.current && preview.latest.status === 'succeeded') && (
                            <Link href={`${urls.deployments(project.slug, repository.slug)}/${preview.latest.number}`} className="justify-self-start">
                                <DeploymentBadge deployment={preview.latest} />
                            </Link>
                        )}
                    </div>
                )}
                <div className="grid gap-2">
                    <h3 className="font-medium">Changes</h3>
                    <Link href={`${base}/changes`} className="flex items-center gap-2 underline-offset-4 hover:underline">
                        {plural(pull.files_count, 'file', 'files')} <DiffStat additions={pull.additions} deletions={pull.deletions} />
                    </Link>
                </div>
            </aside>
        </div>
    );
}

function ThreadPlace({ thread, base }: { thread: PullThread; base: string }) {
    return (
        <div className="border-b">
            <p className="bg-muted/40 flex flex-wrap items-center gap-2 border-b px-4 py-2 text-xs">
                <Link href={`${base}/changes#file-${thread.path}`} className="font-mono break-all underline-offset-4 hover:underline">
                    {thread.path}
                    {thread.line !== null && `:${thread.line}`}
                </Link>
                {thread.line === null && <Badge variant="outline">The line changed since</Badge>}
            </p>
            {thread.excerpt && (
                <table className="w-full border-collapse">
                    <tbody>
                        <DiffLines lines={thread.excerpt} path={thread.path!} />
                    </tbody>
                </table>
            )}
        </div>
    );
}

function ReviewItem({ item }: { item: Extract<PullTimelineItem, { kind: 'review' }> }) {
    const { icon: Icon, tone, text } = VERDICT[item.verdict];

    return (
        <div className={cn('rounded-lg border', item.body_html ? 'p-4' : 'px-4 py-2.5')}>
            <p className="text-muted-foreground flex flex-wrap items-center gap-x-2 text-sm">
                <Icon className={cn('size-4', tone)} />
                <span className="text-foreground font-medium">{item.by ?? 'A deleted account'}</span> {text}
                <span title={formatDateTime(item.at)}>{timeAgo(item.at)}</span>
                {item.stale && item.verdict !== 'comment' && <Badge variant="outline">Before the last push</Badge>}
            </p>
            {item.body_html && (
                <div className="mt-3">
                    <Prose html={item.body_html} />
                </div>
            )}
        </div>
    );
}

function Reviewers({
    pull,
    reviewers,
    people,
    base,
    can,
}: {
    pull: PullInfo;
    reviewers: PullReviewer[];
    people: Props['people'] & object;
    base: string;
    can: boolean;
}) {
    const asked = reviewers.filter((reviewer) => reviewer.asked).map((reviewer) => reviewer.id);
    const free = people.filter((person) => !asked.includes(person.id));
    const ask = (ids: number[]) => router.put(`${base}/reviewers`, { reviewers: ids }, { preserveScroll: true });

    return (
        <div className="grid gap-2">
            <h3 className="font-medium">Reviewers</h3>
            {reviewers.length === 0 && <p className="text-muted-foreground">Nobody yet.</p>}
            <ul className="grid gap-1.5">
                {reviewers.map((reviewer) => {
                    const verdict = reviewer.verdict && !reviewer.stale ? VERDICT[reviewer.verdict] : null;
                    const Icon = verdict?.icon ?? CircleDashed;

                    return (
                        <li key={reviewer.id} className="flex items-center gap-2">
                            <Icon
                                role="img"
                                aria-label={verdict?.text ?? 'has not looked at the last commits'}
                                className={cn('size-4 shrink-0', verdict?.tone ?? 'text-muted-foreground')}
                            />
                            <span className="min-w-0 truncate">{reviewer.name}</span>
                            {can && pull.status === 'open' && reviewer.asked && !reviewer.verdict && (
                                <button
                                    type="button"
                                    className="text-muted-foreground ml-auto text-xs hover:underline"
                                    onClick={() => ask(asked.filter((id) => id !== reviewer.id))}
                                >
                                    Remove
                                </button>
                            )}
                        </li>
                    );
                })}
            </ul>
            {can && pull.status === 'open' && free.length > 0 && (
                <Select value="" onValueChange={(id) => ask([...asked, Number(id)])}>
                    <SelectTrigger aria-label="Ask somebody to look at it" className="h-8">
                        <SelectValue placeholder="Ask somebody" />
                    </SelectTrigger>
                    <SelectContent>
                        {free.map((person) => (
                            <SelectItem key={person.id} value={String(person.id)}>
                                {person.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            )}
        </div>
    );
}

function Line({ state, children }: { state: 'yes' | 'no' | 'wait'; children: ReactNode }) {
    const [Icon, tone] = {
        yes: [Check, 'text-emerald-600 dark:text-emerald-400'] as const,
        no: [X, 'text-red-600 dark:text-red-400'] as const,
        wait: [CircleDashed, 'text-muted-foreground'] as const,
    }[state];

    return (
        <li className="flex items-start gap-2 text-sm">
            <Icon aria-hidden="true" className={cn('mt-0.5 size-4 shrink-0', tone)} />
            <div className="min-w-0 flex-1">{children}</div>
        </li>
    );
}

function MergeBox({
    project,
    repository,
    can,
    pull,
    pipeline,
    merge,
    may,
    base,
}: Pick<Props, 'project' | 'repository' | 'can' | 'pull' | 'pipeline' | 'may'> & { merge: PullMerge; base: string }) {
    const form = useForm<{ method: string; head_sha: string; delete_branch: boolean }>({
        method: 'merge',
        head_sha: pull.head_sha,
        delete_branch: true,
    });
    const errors = form.errors as Record<string, string>;

    if (!merge.open) {
        return (
            <Card>
                <CardContent className="flex flex-wrap items-center justify-between gap-3 pt-6">
                    <p className="text-sm">
                        {pull.status === 'merged' ? (
                            <>
                                Merged into <span className="font-mono text-[13px]">{pull.target}</span>
                                {pull.finished_by && ` by ${pull.finished_by}`}.
                            </>
                        ) : (
                            'It was closed without merging.'
                        )}
                    </p>
                    <div className="flex flex-wrap gap-2">
                        {merge.can_delete_branch && (
                            <Button variant="outline" onClick={() => router.delete(`${base}/branch`, { preserveScroll: true })}>
                                Delete the branch
                            </Button>
                        )}
                        {pull.status === 'closed' && may.edit && (
                            <Button variant="outline" onClick={() => router.put(`${base}/state`, { open: true }, { preserveScroll: true })}>
                                Open it again
                            </Button>
                        )}
                    </div>
                </CardContent>
            </Card>
        );
    }

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, head_sha: pull.head_sha }));
        form.post(`${base}/merge`, { preserveScroll: true });
    };
    // Conflicts, approvals, the pipeline and the scan have a line of their own
    const others = merge.waiting.filter((reason) => !/conflicts|approval|pipeline|security/.test(reason));

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">{merge.ready ? 'It can be merged' : 'It cannot be merged yet'}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4">
                <ul className="grid gap-2">
                    {merge.conflicts.length > 0 ? (
                        <Line state="no">
                            Both branches changed the same lines of{' '}
                            {merge.conflicts.map((path) => (
                                <span key={path} className="font-mono text-[13px]">
                                    {path}{' '}
                                </span>
                            ))}
                            <span className="text-muted-foreground block text-xs">
                                Merge {pull.target} into {pull.source} on your computer, choose what stays, and push.
                            </span>
                        </Line>
                    ) : (
                        <Line state="yes">No conflicts with {pull.target}</Line>
                    )}
                    {merge.approvals_needed > 0 ? (
                        <Line state={merge.approvals >= merge.approvals_needed ? 'yes' : 'wait'}>
                            {merge.approvals} of {plural(merge.approvals_needed, 'approval', 'approvals')} for the last commit
                        </Line>
                    ) : (
                        merge.approvals > 0 && <Line state="yes">{plural(merge.approvals, 'approval', 'approvals')}</Line>
                    )}
                    {pipeline ? (
                        <li className="flex items-start gap-2 text-sm">
                            <StatusIcon status={pipeline.status} className="mt-0.5" />
                            <span>
                                <Link
                                    href={urls.pipeline(project.slug, repository.slug, pipeline.number)}
                                    className="underline-offset-4 hover:underline"
                                >
                                    Pipeline #{pipeline.number}
                                </Link>
                                {merge.pipeline_needed && <span className="text-muted-foreground"> · has to pass</span>}
                            </span>
                        </li>
                    ) : (
                        merge.pipeline_needed && <Line state="wait">The last commit has no pipeline, and {pull.target} asks for one that passed</Line>
                    )}
                    <SecurityLine merge={merge} project={project} repository={repository} pull={pull} canDecide={can.manage} />
                    {others.map((reason) => (
                        <Line key={reason} state="wait">
                            {reason}
                        </Line>
                    ))}
                </ul>

                {merge.refusal ? (
                    <p className="text-muted-foreground text-sm">{merge.refusal}</p>
                ) : (
                    <form onSubmit={submit} className="grid gap-3 border-t pt-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <Button disabled={!merge.ready || form.processing}>
                                <GitMerge />
                                Merge
                            </Button>
                            <Select value={form.data.method} onValueChange={(method) => form.setData('method', method)}>
                                <SelectTrigger aria-label="How" className="w-64">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="merge">Keep every commit</SelectItem>
                                    <SelectItem value="squash">As a single commit</SelectItem>
                                </SelectContent>
                            </Select>
                            {pull.source !== repository.default_branch && (
                                <Label className="flex items-center gap-2 font-normal">
                                    <Checkbox
                                        checked={form.data.delete_branch}
                                        onCheckedChange={(checked) => form.setData('delete_branch', checked === true)}
                                    />
                                    Then delete the branch
                                </Label>
                            )}
                        </div>
                        <InputError message={errors.merge ?? errors.pull_request} />
                    </form>
                )}
                {may.edit && (
                    <div className="flex flex-wrap gap-2">
                        {pull.draft && (
                            <Button variant="outline" size="sm" onClick={() => router.put(base, { draft: false }, { preserveScroll: true })}>
                                It is ready
                            </Button>
                        )}
                        <Button variant="outline" size="sm" onClick={() => router.put(`${base}/state`, { open: false }, { preserveScroll: true })}>
                            Close without merging
                        </Button>
                    </div>
                )}
                {!can.write && <p className="text-muted-foreground text-xs">Your role reads and comments.</p>}
            </CardContent>
        </Card>
    );
}

/** What the pull request brings, compared with the branch it goes into. */
function SecurityLine({
    merge,
    project,
    repository,
    pull,
    canDecide,
}: Pick<Props, 'project' | 'repository' | 'pull'> & { merge: PullMerge; canDecide: boolean }) {
    if (merge.findings === null) {
        return <Line state="wait">The security scan is not over yet</Line>;
    }

    if (merge.findings.length === 0) {
        return <Line state="yes">No new problem of security</Line>;
    }

    const bad = merge.findings.some((finding) => ['high', 'critical'].includes(finding.severity));

    return (
        <Line state={bad ? 'no' : 'wait'}>
            <details>
                <summary className="cursor-pointer">
                    Brings {plural(merge.findings.length, 'problem of security', 'problems of security')}
                    {bad && merge.security_needed && <span className="text-muted-foreground"> · {pull.target} takes none that is high or worse</span>}
                </summary>
                <ul className="mt-2 divide-y rounded-lg border">
                    {merge.findings.map((finding) => (
                        <Finding
                            key={finding.fingerprint}
                            finding={{ ...finding, repository: `${project.slug}/${repository.slug}`, branch: pull.source, can_decide: canDecide }}
                            commit={pull.head_sha}
                        />
                    ))}
                </ul>
            </details>
        </Line>
    );
}

function Changes({ project, repository, pull, diff, only, threads, notes, may, base }: Props & { base: string }) {
    const [picked, setPicked] = useState<{ path: string; side: DiffSide; line: number } | null>(null);
    const placed = threads!.filter((thread) => thread.line !== null);
    const lost = threads!.filter((thread) => thread.line === null);
    const open = pull.status === 'open';
    // The checks looked at the whole repository: what they say about these lines stands next to them, the rest above
    const inDiff = new Set(
        diff!.files.flatMap((file) =>
            file.hunks.flatMap((hunk) => hunk.lines.filter((line) => line[2] !== null).map((line) => `${file.path}:${line[2]}`)),
        ),
    );
    const isPlaced = (note: CodeNote) => note.line !== null && inDiff.has(`${note.path}:${note.line}`);
    const elsewhere = notes!.filter((note) => !isPlaced(note));

    const under = (path: string, side: DiffSide, line: number) => {
        const here = placed.filter((thread) => thread.path === path && thread.side === side && thread.line === line);
        const writing = picked !== null && picked.path === path && picked.side === side && picked.line === line;

        const said = side === 'new' ? notes!.filter((note) => note.path === path && note.line === line) : [];

        return here.length === 0 && said.length === 0 && !writing ? null : (
            <div className="grid gap-3">
                {said.map((note) => (
                    <Note key={note.id} note={note} />
                ))}
                {here.map((thread) => (
                    <Thread key={thread.id} thread={thread} base={base} />
                ))}
                {writing && (
                    <CommentForm
                        url={`${base}/comments`}
                        data={{ path, side, line, head_sha: pull.head_sha }}
                        label={`About line ${line}`}
                        button="Comment"
                        autoFocus
                        onDone={() => setPicked(null)}
                        onCancel={() => setPicked(null)}
                    />
                )}
            </div>
        );
    };

    return (
        <div className="grid gap-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-muted-foreground text-sm">{open && 'Point at a line to say something about it.'}</p>
                {may.review && open && <ReviewDialog pull={pull} base={base} />}
            </div>
            {elsewhere.length > 0 && (
                <details className="rounded-lg border px-4 py-2 text-sm">
                    <summary className="cursor-pointer font-medium">
                        {elsewhere.length === notes!.length
                            ? plural(elsewhere.length, 'remark of the checks', 'remarks of the checks')
                            : plural(elsewhere.length, 'more remark of the checks', 'more remarks of the checks')}
                    </summary>
                    <ul className="mt-2 divide-y">
                        {elsewhere.map((note) => (
                            <li key={note.id} className="py-3">
                                <Note
                                    note={note}
                                    href={
                                        note.path
                                            ? urls.blob(project.slug, repository.slug, pull.head_sha, note.path) + (note.line ? `#L${note.line}` : '')
                                            : undefined
                                    }
                                />
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            <DiffView
                diff={diff!}
                only={only ?? null}
                baseUrl={`${base}/changes`}
                onPick={(path, side, line) => setPicked({ path, side, line })}
                under={under}
            />
            {lost.length > 0 && (
                <div className="grid gap-3">
                    <h3 className="text-sm font-medium">About lines that changed since</h3>
                    {lost.map((thread) => (
                        <Thread key={thread.id} thread={thread} base={base}>
                            <ThreadPlace thread={thread} base={base} />
                        </Thread>
                    ))}
                </div>
            )}
        </div>
    );
}

function ReviewDialog({ pull, base }: { pull: PullInfo; base: string }) {
    const form = useForm({ verdict: 'approved', body: '', head_sha: pull.head_sha });
    const errors = form.errors as Record<string, string>;
    const choices = [
        ['approved', 'Approve', 'It can go in.'],
        ['changes', 'Ask for changes', 'It should not go in as it is.'],
        ['comment', 'Just say something', 'Neither yes nor no.'],
    ];

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(`${base}/reviews`);
    };

    return (
        <Dialog>
            <DialogTrigger asChild>
                <Button>Finish the review</Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Your review</DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-2">
                        {choices.map(([value, title, text]) => (
                            <label key={value} className="has-checked:border-foreground flex cursor-pointer gap-3 rounded-md border p-3 text-sm">
                                <input
                                    type="radio"
                                    name="verdict"
                                    checked={form.data.verdict === value}
                                    onChange={() => form.setData('verdict', value)}
                                    className="accent-foreground mt-0.5"
                                />
                                <span>
                                    <span className="font-medium">{title}</span>
                                    <span className="text-muted-foreground block text-xs">{text}</span>
                                </span>
                            </label>
                        ))}
                    </div>
                    <Textarea
                        aria-label="What you think"
                        placeholder="What you think, if there is something to add"
                        rows={4}
                        value={form.data.body}
                        onChange={(e) => form.setData('body', e.target.value)}
                    />
                    <InputError message={errors.verdict ?? errors.body} />
                    <DialogFooter>
                        <Button disabled={form.processing}>Send</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function EditDialog({ pull, base, branches }: { pull: PullInfo; base: string; branches: string[] }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ title: pull.title, description: pull.description ?? '', target: pull.target, draft: pull.draft });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.put(base, { preserveScroll: true, onSuccess: () => setOpen(false) });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="outline" size="sm">
                    Edit
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Edit the pull request</DialogTitle>
                    </DialogHeader>
                    <div className="grid gap-2">
                        <Label htmlFor="edit-title">Title</Label>
                        <Input
                            id="edit-title"
                            value={form.data.title}
                            onChange={(e) => form.setData('title', e.target.value)}
                            maxLength={200}
                            required
                        />
                        <InputError message={form.errors.title} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="edit-description">Description</Label>
                        <Textarea
                            id="edit-description"
                            rows={8}
                            value={form.data.description}
                            onChange={(e) => form.setData('description', e.target.value)}
                        />
                        <InputError message={form.errors.description} />
                    </div>
                    {pull.status === 'open' && branches.length > 0 && (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor="edit-target">Bring it into</Label>
                                <Select value={form.data.target} onValueChange={(target) => form.setData('target', target)}>
                                    <SelectTrigger id="edit-target" className="font-mono">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {branches
                                            .filter((branch) => branch !== pull.source)
                                            .map((branch) => (
                                                <SelectItem key={branch} value={branch} className="font-mono">
                                                    {branch}
                                                </SelectItem>
                                            ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={form.errors.target} />
                            </div>
                            <Label className="flex items-center gap-2 font-normal">
                                <Checkbox checked={form.data.draft} onCheckedChange={(checked) => form.setData('draft', checked === true)} />
                                It is a draft
                            </Label>
                        </>
                    )}
                    <DialogFooter>
                        <Button disabled={form.processing}>Save</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
