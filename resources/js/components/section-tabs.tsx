import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';

export interface SectionTab {
    title: string;
    url: string;
    /** How many wait there. */
    count?: number;
}

/** The pages of one thing, a project or a repository, under its name. On a phone the row scrolls. */
export function SectionTabs({ tabs, current, label }: { tabs: SectionTab[]; current: string; label: string }) {
    return (
        <nav aria-label={label} className="-mx-4 overflow-x-auto border-b px-4 [scrollbar-width:none] md:-mx-6 md:px-6">
            <ul className="flex gap-5">
                {tabs.map((tab) => (
                    <li key={tab.title} className="shrink-0">
                        <Link
                            href={tab.url}
                            aria-current={tab.title === current ? 'page' : undefined}
                            className={cn(
                                '-mb-px flex items-center gap-1.5 border-b-2 pb-2.5 text-sm whitespace-nowrap transition-colors',
                                tab.title === current
                                    ? 'border-foreground font-medium'
                                    : 'text-muted-foreground hover:text-foreground border-transparent',
                            )}
                        >
                            {tab.title}
                            {!!tab.count && <span className="bg-muted rounded-full px-1.5 text-xs tabular-nums">{tab.count}</span>}
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}
