import { Button } from '@/components/ui/button';
import { copyText } from '@/lib/hub';
import { Check, Copy } from 'lucide-react';
import { useState } from 'react';

export function CopyButton({ text, label = 'Copy' }: { text: string; label?: string }) {
    const [state, setState] = useState<'idle' | 'copied' | 'failed'>('idle');

    const copy = async () => {
        setState((await copyText(text)) ? 'copied' : 'failed');
        setTimeout(() => setState('idle'), 1500);
    };

    return (
        <Button type="button" variant="outline" onClick={copy}>
            {state === 'copied' ? <Check /> : <Copy />}
            {state === 'copied' ? 'Copied' : state === 'failed' ? 'Copy failed' : label}
        </Button>
    );
}
