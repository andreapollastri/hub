import { highlight } from '@/lib/highlight';
import { cn } from '@/lib/utils';
import { useEffect, useMemo, useState } from 'react';

/** The line an address points at: "#L12". */
const lineOf = (hash: string): number | null => {
    const found = /^#L(\d+)$/.exec(hash);

    return found ? Number(found[1]) : null;
};

/** Read-only code with line numbers and syntax highlighting. With "linked", every number is an address of its own. */
export function CodeBlock({
    code,
    language,
    numbers = true,
    linked = false,
    className,
}: {
    code: string;
    language: string | null;
    numbers?: boolean;
    linked?: boolean;
    className?: string;
}) {
    const html = useMemo(() => highlight(code, language), [code, language]);
    const lines = useMemo(() => code.replace(/\n$/, '').split('\n').length, [code]);

    const [marked, setMarked] = useState<number | null>(null);

    useEffect(() => {
        if (!linked) {
            return;
        }

        const read = () => setMarked(lineOf(window.location.hash));
        read();
        document.getElementById(window.location.hash.slice(1))?.scrollIntoView({ block: 'center' });
        window.addEventListener('hashchange', read);

        return () => window.removeEventListener('hashchange', read);
    }, [linked]);

    return (
        <div className={cn('relative flex overflow-x-auto font-mono text-[13px] leading-6', className)}>
            {marked !== null && marked <= lines && (
                // A line is 24 pixels high, below a margin of 12
                <span
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-x-0 h-6 bg-amber-200/40 dark:bg-amber-400/15"
                    style={{ top: 12 + (marked - 1) * 24 }}
                />
            )}
            {numbers && linked && (
                <pre className="text-muted-foreground py-3 pr-3 pl-4 text-right select-none">
                    {Array.from({ length: lines }, (_, i) => (
                        <a key={i} id={`L${i + 1}`} href={`#L${i + 1}`} aria-label={`Line ${i + 1}`} className="hover:text-foreground block">
                            {i + 1}
                        </a>
                    ))}
                </pre>
            )}
            {numbers && !linked && (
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
