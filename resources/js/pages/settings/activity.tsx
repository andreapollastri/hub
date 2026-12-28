import { AuditEvents, Pager } from '@/components/audit-events';
import HeadingSmall from '@/components/heading-small';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type AuditEventInfo } from '@/types/hub';
import { Head, Link } from '@inertiajs/react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Activity', href: urls.activity() }];

interface Props {
    events: AuditEventInfo[];
    previous: string | null;
    next: string | null;
    days: number;
}

export default function Activity({ events, previous, next, days }: Props) {
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Activity" />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall
                        title="Activity"
                        description={`What was done with your account: sign-ins, tokens, keys, pushes and clones.${days > 0 ? ` Hub keeps it for ${days} days.` : ''}`}
                    />

                    {events.length === 0 ? (
                        <p className="text-muted-foreground text-sm">Nothing yet.</p>
                    ) : (
                        <>
                            <AuditEvents events={events} />
                            <Pager previous={previous} next={next} />
                        </>
                    )}

                    <p className="text-muted-foreground text-sm">
                        Something here was not you? Change your{' '}
                        <Link href="/settings/password" className="text-foreground font-medium underline underline-offset-4">
                            password
                        </Link>
                        , which also signs out every other browser, then revoke the{' '}
                        <Link href={urls.tokens()} className="text-foreground font-medium underline underline-offset-4">
                            tokens
                        </Link>{' '}
                        and delete the{' '}
                        <Link href={urls.sshKeys()} className="text-foreground font-medium underline underline-offset-4">
                            SSH keys
                        </Link>{' '}
                        you do not recognise.
                    </p>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
