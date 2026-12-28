import { repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Findings, SeverityCounts } from '@/components/security';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { timeAgo, urls } from '@/lib/hub';
import { type FindingsPage, type RepositoryPageProps } from '@/types/hub';
import { Head, Link, router, usePoll } from '@inertiajs/react';
import { LoaderCircle, ShieldCheck } from 'lucide-react';
import { useEffect } from 'react';

interface Props extends RepositoryPageProps, FindingsPage {
    scan: { commit: string; running: boolean; at: number | null; files: number; remark: string | null; error: string | null } | null;
    empty: boolean;
    refuse_secrets: boolean;
}

export default function RepositorySecurity({ project, repository, can, scan, empty, refuse_secrets, ...page }: Props) {
    const url = urls.repositorySecurity(project.slug, repository.slug);
    const running = scan?.running ?? false;
    const { start, stop } = usePoll(3000, { only: ['scan', 'findings', 'severities', 'kinds'] }, { autoStart: false });

    useEffect(() => {
        if (running) {
            start();
        } else {
            stop();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [running]);

    return (
        <AppLayout breadcrumbs={[...repositoryBreadcrumbs(project, repository), { title: 'Security', href: url }]}>
            <Head title={`Security · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Security" />

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-muted-foreground text-sm">
                        {empty ? (
                            'There is no code yet.'
                        ) : running ? (
                            'Looking at the last commit…'
                        ) : scan === null ? (
                            'Nobody has looked at the last commit yet.'
                        ) : (
                            <>
                                Hub looked at {scan.files.toLocaleString('en')} files of{' '}
                                <Link
                                    href={urls.commit(project.slug, repository.slug, scan.commit)}
                                    className="font-mono text-[13px] underline-offset-4 hover:underline"
                                >
                                    {scan.commit.slice(0, 7)}
                                </Link>{' '}
                                on {repository.default_branch} {timeAgo(scan.at)}.
                            </>
                        )}
                    </p>
                    {can.write && !empty && (
                        <Button variant="outline" disabled={running} onClick={() => router.post(`${url}/scan`, {}, { preserveScroll: true })}>
                            {running ? <LoaderCircle className="animate-spin" /> : <ShieldCheck />}
                            Look again
                        </Button>
                    )}
                </div>

                {(scan?.error ?? scan?.remark) && (
                    <Alert variant={scan?.error ? 'destructive' : 'default'}>
                        <AlertDescription>{scan?.error ?? scan?.remark}</AlertDescription>
                    </Alert>
                )}

                <SeverityCounts severities={page.severities} />
                <Findings {...page} url={url} nothing={page.filters.state === 'open' ? 'Nothing to look at.' : 'None.'} />

                <Label className="flex items-start gap-3 border-t pt-6 font-normal">
                    <Checkbox
                        checked={refuse_secrets}
                        disabled={!can.manage}
                        onCheckedChange={(checked) => router.put(url, { refuse_secrets: checked === true }, { preserveScroll: true })}
                        className="mt-0.5"
                    />
                    <span className="grid gap-1">
                        <span className="font-medium">Refuse a push that carries a secret</span>
                        <span className="text-muted-foreground">
                            Before it is in the history. Who pushes reads where it is, and can say that it is not one.
                        </span>
                    </span>
                </Label>
            </div>
        </AppLayout>
    );
}
