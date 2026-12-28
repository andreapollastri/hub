import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { highlightLines, languageFor } from '@/lib/highlight';
import { plural } from '@/lib/hub';
import { cn } from '@/lib/utils';
import { type Diff, type DiffFile, type DiffLine, type DiffSide } from '@/types/hub';
import { Link } from '@inertiajs/react';
import { ChevronDown, ChevronRight, MessageSquarePlus } from 'lucide-react';
import { Fragment, useMemo, useState, type ReactNode } from 'react';

const TONE: Record<string, string> = {
    '+': 'bg-emerald-50 dark:bg-emerald-950/40',
    '-': 'bg-red-50 dark:bg-red-950/40',
};

const STATUS: Record<string, string> = { added: 'New', deleted: 'Deleted', renamed: 'Renamed' };

/** "+12 −3", with the colours of the lines. */
export function DiffStat({ additions, deletions }: { additions: number; deletions: number }) {
    return (
        <span className="font-mono text-xs whitespace-nowrap">
            <span className="text-emerald-700 dark:text-emerald-400">+{additions}</span>{' '}
            <span className="text-red-700 dark:text-red-400">−{deletions}</span>
        </span>
    );
}

/** The two sides of a block, coloured as a whole: a line alone does not say that it is inside a comment. */
function useColours(lines: DiffLine[], path: string): string[] {
    return useMemo(() => {
        const language = languageFor(path);
        const side = (skip: string) =>
            highlightLines(
                lines
                    .filter(([sign]) => sign !== skip)
                    .map((line) => line[3])
                    .join('\n'),
                language,
            );
        const [before, after] = [side('+'), side('-')];
        let [i, j] = [0, 0];

        return lines.map(([sign]) => {
            if (sign === '-') {
                return before[i++] ?? '';
            }

            if (sign === ' ') {
                i++;
            }

            return after[j++] ?? '';
        });
    }, [lines, path]);
}

/** Some lines of a diff, as a table: old number, new number, text. */
export function DiffLines({
    lines,
    path,
    onPick,
    under,
}: {
    lines: DiffLine[];
    path: string;
    /** Somebody wants to say something about a line. */
    onPick?: (side: DiffSide, line: number) => void;
    /** What to show under a line: the conversations about it. */
    under?: (side: DiffSide, line: number) => ReactNode;
}) {
    const html = useColours(lines, path);

    return (
        <>
            {lines.map(([sign, old, now], i) => {
                const side: DiffSide = sign === '-' ? 'old' : 'new';
                const line = (sign === '-' ? old : now)!;
                const below = under?.(side, line);

                return (
                    <Fragment key={i}>
                        <tr className={cn('group', TONE[sign])}>
                            <td className="text-muted-foreground w-px px-2 text-right align-top text-xs leading-6 whitespace-nowrap select-none">
                                {old}
                            </td>
                            <td className="text-muted-foreground relative w-px px-2 text-right align-top text-xs leading-6 whitespace-nowrap select-none">
                                {now}
                                {onPick && (
                                    <button
                                        type="button"
                                        onClick={() => onPick(side, line)}
                                        aria-label={`Comment on line ${line}`}
                                        className="bg-primary text-primary-foreground absolute top-0.5 -right-2.5 z-10 grid size-5 place-items-center rounded opacity-0 group-hover:opacity-100 focus-visible:opacity-100"
                                    >
                                        <MessageSquarePlus className="size-3.5" />
                                    </button>
                                )}
                            </td>
                            <td className="w-full pr-4 align-top">
                                <pre className="pl-4 font-mono text-[13px] leading-6 break-all whitespace-pre-wrap">
                                    <span aria-hidden="true" className="text-muted-foreground -ml-3 inline-block w-3 select-none">
                                        {sign.trim()}
                                    </span>
                                    <code dangerouslySetInnerHTML={{ __html: html[i] || ' ' }} />
                                </pre>
                            </td>
                        </tr>
                        {below && (
                            <tr>
                                <td colSpan={3} className="bg-muted/40 border-y p-3">
                                    <div className="max-w-3xl">{below}</div>
                                </td>
                            </tr>
                        )}
                    </Fragment>
                );
            })}
        </>
    );
}

function FileDiff({
    file,
    wholeUrl,
    onPick,
    under,
}: {
    file: DiffFile;
    wholeUrl: (path: string) => string;
    onPick?: (path: string, side: DiffSide, line: number) => void;
    under?: (path: string, side: DiffSide, line: number) => ReactNode;
}) {
    const [open, setOpen] = useState(true);
    const nothing = file.binary
        ? 'A binary file.'
        : file.large
          ? null
          : file.status === 'renamed'
            ? 'Renamed without other changes.'
            : file.mode
              ? `Mode ${file.mode}.`
              : 'An empty file.';

    return (
        <Card id={`file-${file.path}`} className="scroll-mt-4 gap-0 overflow-hidden py-0">
            <div className={cn('flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2', open && 'border-b')}>
                <button type="button" onClick={() => setOpen(!open)} aria-expanded={open} className="flex min-w-0 items-center gap-1.5 text-left">
                    {open ? <ChevronDown className="size-4 shrink-0" /> : <ChevronRight className="size-4 shrink-0" />}
                    <span className="font-mono text-[13px] font-medium break-all">
                        {file.old_path && file.old_path !== file.path && (
                            <span className="text-muted-foreground font-normal">{file.old_path} → </span>
                        )}
                        {file.path}
                    </span>
                </button>
                {STATUS[file.status] && <span className="text-muted-foreground text-xs">{STATUS[file.status]}</span>}
                <span className="ml-auto">
                    <DiffStat additions={file.additions} deletions={file.deletions} />
                </span>
            </div>
            {open &&
                (file.hunks.length > 0 ? (
                    <div className="overflow-x-auto">
                        <table className="w-full border-collapse">
                            <tbody>
                                {file.hunks.map((hunk, i) => (
                                    <Fragment key={i}>
                                        <tr className="text-muted-foreground bg-muted/60">
                                            <td colSpan={2} className="px-2 text-center text-xs select-none">
                                                ⋯
                                            </td>
                                            <td className="px-1 py-0.5 font-mono text-xs break-all">{hunk.title}</td>
                                        </tr>
                                        <DiffLines
                                            lines={hunk.lines}
                                            path={file.path}
                                            onPick={onPick && ((side, line) => onPick(file.path, side, line))}
                                            under={under && ((side, line) => under(file.path, side, line))}
                                        />
                                    </Fragment>
                                ))}
                            </tbody>
                        </table>
                    </div>
                ) : (
                    <p className="text-muted-foreground flex flex-wrap items-center gap-3 p-4 text-sm">
                        {nothing ?? (
                            <>
                                {plural(file.additions + file.deletions, 'line', 'lines')} changed here.
                                <Button variant="outline" size="sm" asChild>
                                    <Link href={wholeUrl(file.path)}>Show this file</Link>
                                </Button>
                            </>
                        )}
                    </p>
                ))}
        </Card>
    );
}

/** The files of a diff, with a list of them to jump to. */
export function DiffView({
    diff,
    only,
    baseUrl,
    onPick,
    under,
}: {
    diff: Diff;
    /** The page shows this file alone. */
    only: string | null;
    baseUrl: string;
    onPick?: (path: string, side: DiffSide, line: number) => void;
    under?: (path: string, side: DiffSide, line: number) => ReactNode;
}) {
    return (
        <div className="grid gap-4">
            <div className="text-muted-foreground flex flex-wrap items-center gap-3 text-sm">
                <span>{plural(diff.files_count, 'file changed', 'files changed')}</span>
                <DiffStat additions={diff.additions} deletions={diff.deletions} />
                {only !== null && (
                    <Button variant="outline" size="sm" asChild>
                        <Link href={baseUrl}>All the files</Link>
                    </Button>
                )}
            </div>
            {diff.files.length > 3 && (
                <details className="rounded-lg border px-4 py-2 text-sm">
                    <summary className="cursor-pointer font-medium">List of the files</summary>
                    <ul className="mt-2 grid gap-1 pb-1">
                        {diff.files.map((file) => (
                            <li key={file.path} className="flex items-center justify-between gap-3">
                                <a href={`#file-${file.path}`} className="min-w-0 truncate font-mono text-[13px] hover:underline">
                                    {file.path}
                                </a>
                                <DiffStat additions={file.additions} deletions={file.deletions} />
                            </li>
                        ))}
                    </ul>
                </details>
            )}
            {diff.files.map((file) => (
                <FileDiff
                    key={file.path}
                    file={file}
                    wholeUrl={(path) => `${baseUrl}?file=${encodeURIComponent(path)}`}
                    onPick={onPick}
                    under={under}
                />
            ))}
            {diff.cut && (
                <p className="text-muted-foreground text-sm">
                    There are more files than a page can show. Compare the branches on your computer to see them all.
                </p>
            )}
            {diff.files_count === 0 && <p className="text-muted-foreground text-sm">Nothing changed.</p>}
        </div>
    );
}
