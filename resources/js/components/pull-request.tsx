import { StatusIcon } from '@/components/pipeline';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { formatDateTime, timeAgo, urls } from '@/lib/hub';
import { cn } from '@/lib/utils';
import { type PipelineSummary, type PullComment, type PullStatus, type PullThread } from '@/types/hub';
import { Link, router, useForm } from '@inertiajs/react';
import { Check, GitMerge, GitPullRequest, GitPullRequestClosed, GitPullRequestDraft } from 'lucide-react';
import { useState, type FormEventHandler, type ReactNode } from 'react';

const LOOK = {
    open: { label: 'Open', icon: GitPullRequest, tone: 'text-emerald-600 dark:text-emerald-400' },
    draft: { label: 'Draft', icon: GitPullRequestDraft, tone: 'text-muted-foreground' },
    merged: { label: 'Merged', icon: GitMerge, tone: 'text-violet-600 dark:text-violet-400' },
    closed: { label: 'Closed', icon: GitPullRequestClosed, tone: 'text-red-600 dark:text-red-400' },
};

const look = (status: PullStatus, draft: boolean) => LOOK[status === 'open' && draft ? 'draft' : status];

export function PullIcon({ status, draft }: { status: PullStatus; draft: boolean }) {
    const { icon: Icon, tone, label } = look(status, draft);

    return <Icon role="img" aria-label={label} className={cn('size-4 shrink-0', tone)} />;
}

export function PullBadge({ status, draft }: { status: PullStatus; draft: boolean }) {
    const { icon: Icon, tone, label } = look(status, draft);

    return (
        <Badge variant="outline" className={cn('gap-1.5 font-medium', tone)}>
            <Icon aria-hidden="true" className="size-3.5" />
            {label}
        </Badge>
    );
}

/** The pipeline of a commit, as an icon that opens it. */
export function PipelineLink({
    run,
    project,
    repository,
    text,
}: {
    run: PipelineSummary | null;
    project: string;
    repository: string;
    text?: boolean;
}) {
    return run === null ? null : (
        <Link
            href={urls.pipeline(project, repository, run.number)}
            title={`Pipeline #${run.number}`}
            className="inline-flex items-center gap-1.5 hover:underline"
        >
            <StatusIcon status={run.status} />
            {text && <>Pipeline #{run.number}</>}
        </Link>
    );
}

/** What somebody wrote, as the server made it safe. */
export function Prose({ html }: { html: string }) {
    return (
        <div
            className={cn(
                '[&_blockquote]:text-muted-foreground text-sm leading-relaxed break-words [&_a]:underline [&_a]:underline-offset-4 [&_blockquote]:border-l-2 [&_blockquote]:pl-3',
                '[&_code]:bg-muted [&_pre]:bg-muted [&_code]:rounded [&_code]:px-1 [&_code]:py-0.5 [&_code]:font-mono [&_code]:text-[13px] [&_pre]:overflow-x-auto [&_pre]:rounded-md [&_pre]:p-3 [&_pre_code]:p-0',
                '[&_h1]:font-semibold [&_h2]:font-semibold [&_h3]:font-semibold [&_img]:max-w-full [&_ol]:list-decimal [&_ol]:pl-5 [&_ul]:list-disc [&_ul]:pl-5 [&>*+*]:mt-3',
                '[&_td]:border [&_td]:px-2 [&_td]:py-1 [&_th]:border [&_th]:px-2 [&_th]:py-1 [&_th]:text-left',
            )}
            dangerouslySetInnerHTML={{ __html: html }}
        />
    );
}

/** A box to write in, sent with one button. */
export function CommentForm({
    url,
    data = {},
    label,
    button,
    onDone,
    onCancel,
    autoFocus,
    value = '',
    method = 'post',
}: {
    url: string;
    data?: Record<string, string | number>;
    label: string;
    button: string;
    onDone?: () => void;
    onCancel?: () => void;
    autoFocus?: boolean;
    value?: string;
    method?: 'post' | 'put';
}) {
    const form = useForm({ body: value });
    const errors = form.errors as Record<string, string>;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.transform((typed) => ({ ...typed, ...data }));
        form.submit(method, url, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                form.reset();
                onDone?.();
            },
        });
    };

    return (
        <form onSubmit={submit} className="grid gap-2">
            <Textarea
                aria-label={label}
                placeholder={label}
                value={form.data.body}
                onChange={(e) => form.setData('body', e.target.value)}
                rows={3}
                autoFocus={autoFocus}
                className="bg-background"
            />
            {Object.values(errors).length > 0 && <p className="text-sm text-red-600 dark:text-red-400">{Object.values(errors)[0]}</p>}
            <div className="flex flex-wrap items-center gap-2">
                <Button size="sm" disabled={form.processing || form.data.body.trim() === ''}>
                    {button}
                </Button>
                {onCancel && (
                    <Button type="button" size="sm" variant="ghost" onClick={onCancel}>
                        Cancel
                    </Button>
                )}
                <span className="text-muted-foreground text-xs">Markdown works.</span>
            </div>
        </form>
    );
}

function Comment({ comment, base }: { comment: PullComment; base: string }) {
    const [editing, setEditing] = useState(false);
    const url = `${base}/comments/${comment.id}`;

    return (
        <div className="grid gap-1.5">
            <p className="text-muted-foreground flex flex-wrap items-center gap-x-2 text-xs">
                <span className="text-foreground text-sm font-medium">{comment.by ?? 'Deleted account'}</span>
                <span title={formatDateTime(comment.at)}>{timeAgo(comment.at)}</span>
                {comment.edited && <span>edited</span>}
                <span className="ml-auto flex gap-3">
                    {comment.mine && (
                        <button type="button" className="hover:underline" onClick={() => setEditing(!editing)}>
                            Edit
                        </button>
                    )}
                    {comment.can_delete && (
                        <button
                            type="button"
                            className="hover:underline"
                            onClick={() => window.confirm('Delete this comment, with its answers?') && router.delete(url, { preserveScroll: true })}
                        >
                            Delete
                        </button>
                    )}
                </span>
            </p>
            {editing ? (
                <CommentForm
                    url={url}
                    method="put"
                    value={comment.body}
                    label="Your comment"
                    button="Save"
                    autoFocus
                    onDone={() => setEditing(false)}
                    onCancel={() => setEditing(false)}
                />
            ) : (
                <Prose html={comment.body_html} />
            )}
        </div>
    );
}

/** A conversation: the first comment, its answers, and a place for the next. */
export function Thread({ thread, base, children }: { thread: PullThread; base: string; children?: ReactNode }) {
    const [open, setOpen] = useState(!thread.resolved);
    const [answering, setAnswering] = useState(false);

    if (!open) {
        return (
            <button
                type="button"
                onClick={() => setOpen(true)}
                className="bg-background text-muted-foreground flex w-full items-center gap-2 rounded-lg border px-4 py-2.5 text-left text-sm"
            >
                <Check className="size-4 text-emerald-600 dark:text-emerald-400" />
                <span className="min-w-0 flex-1 truncate">
                    Resolved by {thread.resolved_by ?? 'a deleted account'}: {thread.comments[0].body}
                </span>
                <span className="shrink-0 underline">Show</span>
            </button>
        );
    }

    return (
        <div className="bg-background overflow-hidden rounded-lg border">
            {children}
            <div className="grid gap-4 p-4">
                {thread.comments.map((comment) => (
                    <Comment key={comment.id} comment={comment} base={base} />
                ))}
                {answering ? (
                    <CommentForm
                        url={`${base}/comments`}
                        data={{ thread_id: thread.id }}
                        label="Your answer"
                        button="Answer"
                        autoFocus
                        onDone={() => setAnswering(false)}
                        onCancel={() => setAnswering(false)}
                    />
                ) : (
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" size="sm" onClick={() => setAnswering(true)}>
                            Answer
                        </Button>
                        {thread.can_resolve && (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    router.put(
                                        `${base}/comments/${thread.id}/resolved`,
                                        { resolved: !thread.resolved },
                                        { preserveScroll: true, preserveState: true, onSuccess: () => setOpen(thread.resolved) },
                                    )
                                }
                            >
                                {thread.resolved ? 'Open again' : 'Resolve'}
                            </Button>
                        )}
                    </div>
                )}
            </div>
        </div>
    );
}
