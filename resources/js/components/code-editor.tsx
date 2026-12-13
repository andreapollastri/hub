import { highlight } from '@/lib/highlight';
import { useMemo, useRef, type UIEvent } from 'react';

/**
 * A plain textarea with a highlighted copy of its text underneath.
 *
 * The textarea keeps native editing, selection, undo and accessibility. Its
 * own text is transparent, so what you see is the highlighted layer, which
 * uses the same font metrics and follows the textarea's scroll position.
 */
export function CodeEditor({
    id,
    value,
    onChange,
    language,
}: {
    id: string;
    value: string;
    onChange: (value: string) => void;
    language: string | null;
}) {
    const backdrop = useRef<HTMLPreElement>(null);
    const gutter = useRef<HTMLPreElement>(null);

    // A trailing newline keeps the last, empty line as tall in the copy as in the textarea.
    const html = useMemo(() => highlight(value + '\n', language), [value, language]);
    const numbers = useMemo(() => Array.from({ length: value.split('\n').length }, (_, i) => i + 1).join('\n'), [value]);

    const follow = (event: UIEvent<HTMLTextAreaElement>) => {
        const { scrollTop, scrollLeft } = event.currentTarget;

        if (backdrop.current) {
            backdrop.current.scrollTop = scrollTop;
            backdrop.current.scrollLeft = scrollLeft;
        }

        if (gutter.current) {
            gutter.current.scrollTop = scrollTop;
        }
    };

    return (
        <div className="focus-within:ring-ring/40 flex h-[32rem] font-mono text-[13px] leading-6 [tab-size:4] focus-within:ring-2 focus-within:ring-inset">
            <pre ref={gutter} aria-hidden="true" className="text-muted-foreground overflow-hidden py-3 pr-3 pl-4 text-right select-none">
                {numbers}
            </pre>
            <div className="relative min-w-0 flex-1">
                <pre ref={backdrop} aria-hidden="true" className="pointer-events-none absolute inset-0 m-0 overflow-hidden py-3 pr-4 whitespace-pre">
                    <code dangerouslySetInnerHTML={{ __html: html }} />
                </pre>
                <textarea
                    id={id}
                    value={value}
                    onChange={(event) => onChange(event.target.value)}
                    onScroll={follow}
                    spellCheck={false}
                    autoCapitalize="off"
                    autoCorrect="off"
                    wrap="off"
                    aria-label="File contents"
                    className="caret-foreground absolute inset-0 size-full resize-none overflow-auto bg-transparent py-3 pr-4 whitespace-pre text-transparent outline-hidden"
                />
            </div>
        </div>
    );
}
