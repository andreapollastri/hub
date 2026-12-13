import { highlight } from '@/lib/highlight';
import { cn } from '@/lib/utils';
import { useMemo } from 'react';

/** Read-only code with line numbers and syntax highlighting. */
export function CodeBlock({
    code,
    language,
    numbers = true,
    className,
}: {
    code: string;
    language: string | null;
    numbers?: boolean;
    className?: string;
}) {
    const html = useMemo(() => highlight(code, language), [code, language]);
    const lines = useMemo(() => code.replace(/\n$/, '').split('\n').length, [code]);

    return (
        <div className={cn('flex overflow-x-auto font-mono text-[13px] leading-6', className)}>
            {numbers && (
                <pre aria-hidden="true" className="text-muted-foreground py-3 pr-3 pl-4 text-right select-none">
                    {Array.from({ length: lines }, (_, i) => i + 1).join('\n')}
                </pre>
            )}
            <pre className={cn('flex-1 py-3 pr-4', !numbers && 'pl-4')}>
                <code dangerouslySetInnerHTML={{ __html: html }} />
            </pre>
        </div>
    );
}
