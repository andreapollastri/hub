import { cn } from '@/lib/utils';
import { type CodeNote } from '@/types/hub';
import { Link } from '@inertiajs/react';
import { CircleX, Info, TriangleAlert, type LucideIcon } from 'lucide-react';

const LEVELS: Record<CodeNote['level'], { icon: LucideIcon; tone: string; label: string }> = {
    error: { icon: CircleX, tone: 'text-red-600 dark:text-red-400', label: 'Error' },
    warning: { icon: TriangleAlert, tone: 'text-amber-600 dark:text-amber-400', label: 'Warning' },
    notice: { icon: Info, tone: 'text-blue-600 dark:text-blue-400', label: 'Notice' },
};

/** One remark of a check, or a test that failed. With an address it says where, and leads there. */
export function Note({ note, href, className }: { note: CodeNote; href?: string; className?: string }) {
    const { icon: Icon, tone, label } = LEVELS[note.level];

    return (
        <div className={cn('flex items-start gap-2.5 text-sm', className)}>
            <Icon role="img" aria-label={label} className={cn('mt-0.5 size-4 shrink-0', tone)} />
            <div className="grid min-w-0 flex-1 gap-1">
                {note.title && <p className="font-medium break-words">{note.title}</p>}
                <p className="line-clamp-12 break-words whitespace-pre-wrap">{note.message}</p>
                <p className="text-muted-foreground flex flex-wrap gap-x-2 text-xs">
                    <span>{note.step}</span>
                    {href && note.path && (
                        <Link href={href} className="text-foreground font-mono break-all underline-offset-4 hover:underline">
                            {note.path}
                            {note.line !== null && `:${note.line}`}
                        </Link>
                    )}
                </p>
            </div>
        </div>
    );
}
