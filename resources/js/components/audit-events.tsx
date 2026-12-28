import { formatDateTime, timeAgo, urls } from '@/lib/hub';
import { cn } from '@/lib/utils';
import { type AuditEventInfo } from '@/types/hub';
import { Link } from '@inertiajs/react';

/** "Firefox on Linux" out of a user agent: enough to recognise a computer of your own. */
export function programName(agent: string | null): string | null {
    if (!agent) {
        return null;
    }

    const git = agent.match(/^git\/\S+/);

    if (git) {
        return git[0];
    }

    const browser = [
        ['Edg', 'Edge'],
        ['OPR', 'Opera'],
        ['Firefox', 'Firefox'],
        ['Chrome', 'Chrome'],
        ['Safari', 'Safari'],
    ].find(([mark]) => agent.includes(mark + '/'))?.[1];
    const system = [
        ['iPhone', 'iPhone'],
        ['iPad', 'iPad'],
        ['Android', 'Android'],
        ['Windows', 'Windows'],
        ['Mac OS X', 'macOS'],
        ['Linux', 'Linux'],
    ].find(([mark]) => agent.includes(mark))?.[1];

    return browser ? [browser, system].filter(Boolean).join(' on ') : agent.split(' ')[0];
}

/** Lines of the security log, the newest first. */
export function AuditEvents({ events, withPeople = false }: { events: AuditEventInfo[]; withPeople?: boolean }) {
    return (
        <ul className="divide-y rounded-md border">
            {events.map((event) => (
                <li key={event.id} className="grid gap-x-4 gap-y-0.5 px-4 py-3 sm:grid-cols-[minmax(0,1fr)_auto]">
                    <p className="min-w-0 text-sm break-words">
                        {withPeople && <span className="font-medium">{event.actor ?? 'Somebody unknown'} · </span>}
                        <span className={cn(!withPeople && 'font-medium', event.warning && 'text-amber-700 dark:text-amber-400')}>
                            {event.action}
                        </span>
                        {event.subject && <span className="text-muted-foreground"> · {event.subject}</span>}
                    </p>
                    <time
                        dateTime={new Date(event.at * 1000).toISOString()}
                        title={formatDateTime(event.at)}
                        className="text-muted-foreground text-xs sm:text-right sm:leading-5"
                    >
                        {timeAgo(event.at)}
                    </time>
                    <p className="text-muted-foreground min-w-0 text-xs break-words sm:col-span-2">
                        {event.about && (!event.project || (!event.repository && event.about.includes('/'))) && <>{event.about} · </>}
                        {event.project && (event.repository || !event.about?.includes('/')) && (
                            <>
                                <Link
                                    href={event.repository ? urls.repository(event.project.slug, event.repository) : urls.project(event.project.slug)}
                                    className="hover:text-foreground underline underline-offset-4"
                                >
                                    {[event.project.slug, event.repository].filter(Boolean).join('/')}
                                </Link>{' '}
                                ·{' '}
                            </>
                        )}
                        {[event.door, programName(event.agent), event.ip].filter(Boolean).join(' · ')}
                    </p>
                </li>
            ))}
        </ul>
    );
}

export function Pager({ previous, next }: { previous: string | null; next: string | null }) {
    if (!previous && !next) {
        return null;
    }

    const style = 'text-sm font-medium underline underline-offset-4';

    return (
        <nav aria-label="Pages" className="flex justify-between">
            {previous ? (
                <Link href={previous} className={style}>
                    Newer
                </Link>
            ) : (
                <span />
            )}
            {next && (
                <Link href={next} className={style}>
                    Older
                </Link>
            )}
        </nav>
    );
}
