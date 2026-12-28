import { useEffect, useRef } from 'react';

/**
 * For what is shown once, such as a new token: the form that made it can be a screen further down, and the page
 * stays where it was. Give the ref to the box, and it comes into view whenever its content changes.
 */
export function useInView<T extends HTMLElement>(content: string | null | undefined) {
    const ref = useRef<T>(null);

    useEffect(() => {
        if (content) {
            ref.current?.scrollIntoView({ block: 'nearest' });
        }
    }, [content]);

    return ref;
}
