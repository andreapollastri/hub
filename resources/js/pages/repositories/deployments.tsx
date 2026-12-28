import { CodeBlock } from '@/components/code-block';
import { DeploymentList, EnvironmentCard } from '@/components/deployment';
import InputError from '@/components/input-error';
import { repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { urls } from '@/lib/hub';
import { type DeploymentSummary, type EnvironmentInfo, type RepositoryPageProps } from '@/types/hub';
import { Head, router, useForm, usePage, usePoll } from '@inertiajs/react';
import { Rocket } from 'lucide-react';
import { type FormEventHandler, useEffect, useState } from 'react';

interface Props extends RepositoryPageProps {
    environments: EnvironmentInfo[];
    deployments: DeploymentSummary[];
    environment: string | null;
    branches: string[];
    servers: string[];
    pipelines: boolean;
    file: string;
}

// Radix has no empty value for an item
const ALL = 'all';

export default function RepositoryDeployments({
    project,
    repository,
    can,
    environments,
    deployments,
    environment,
    branches,
    servers,
    pipelines,
    file,
}: Props) {
    const url = urls.deployments(project.slug, repository.slug);
    const base = urls.repository(project.slug, repository.slug);
    const { errors } = usePage().props;
    const [deploying, setDeploying] = useState(false);
    const byHand = environments.filter((one) => !one.pulls && !one.gone);
    const moving =
        deployments.some((deployment) => ['checking', 'queued', 'running'].includes(deployment.status)) || environments.some((one) => one.creating);
    const { start, stop } = usePoll(4000, { only: ['environments', 'deployments'] }, { autoStart: false });

    useEffect(() => {
        if (moving) {
            start();
        } else {
            stop();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [moving]);

    return (
        <AppLayout breadcrumbs={[...repositoryBreadcrumbs(project, repository), { title: 'Deployments', href: url }]}>
            <Head title={`Deployments · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Deployments">
                    {can.write && byHand.length > 0 && (
                        <Button onClick={() => setDeploying(true)}>
                            <Rocket />
                            Deploy
                        </Button>
                    )}
                </RepositoryTitle>

                <InputError message={errors.environment ?? errors.ref} />

                {environments.length === 0 ? (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Nothing is deployed from here yet</CardTitle>
                            <CardDescription>
                                Say in <span className="font-mono text-[13px]">{file}</span> of {repository.default_branch} where it goes. A commit
                                goes out when its pipeline passed and the scan found nothing serious.{' '}
                                <a href={urls.docs('deployments')} className="underline underline-offset-4">
                                    The whole section
                                </a>
                                .
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-3 text-sm">
                            <CodeBlock
                                language="yaml"
                                code={`deploy:\n  production:\n    target: cipi://${servers[0] ?? 'prod-01'}/${repository.slug.replace(/[^a-z0-9]/g, '').slice(0, 20)}\n    approval: required\n    health: /up`}
                            />
                            {can.manage && servers.length === 0 && (
                                <p className="text-muted-foreground">
                                    This project has no server yet. An administrator adds one, or opens it to the project, under Cipi servers.
                                </p>
                            )}
                            {!pipelines && (
                                <p className="text-muted-foreground">Pipelines are off on this server, and only a commit that passed one goes out.</p>
                            )}
                        </CardContent>
                    </Card>
                ) : (
                    <div className="grid grid-cols-1 items-start gap-4 md:grid-cols-2 xl:grid-cols-3">
                        {environments.map((one) => (
                            <EnvironmentCard key={one.name} environment={one} base={base} can={can} settings />
                        ))}
                    </div>
                )}

                {(deployments.length > 0 || environment !== null) && (
                    <Card>
                        <CardHeader className="flex-row flex-wrap items-center justify-between gap-3 space-y-0">
                            <CardTitle className="text-base">History</CardTitle>
                            <Select
                                value={environment ?? ALL}
                                onValueChange={(value) =>
                                    router.get(url, value === ALL ? {} : { environment: value }, { preserveState: true, preserveScroll: true })
                                }
                            >
                                <SelectTrigger className="w-48" aria-label="Environment">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>Every environment</SelectItem>
                                    {environments.map((one) => (
                                        <SelectItem key={one.name} value={one.name}>
                                            {one.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </CardHeader>
                        <CardContent>
                            {deployments.length === 0 ? (
                                <p className="text-muted-foreground text-sm">Nothing went there yet.</p>
                            ) : (
                                <DeploymentList deployments={deployments} base={base} showEnvironment={environment === null} />
                            )}
                        </CardContent>
                    </Card>
                )}
            </div>

            <Dialog open={deploying} onOpenChange={setDeploying}>
                {deploying && (
                    <DeployForm
                        url={url}
                        environments={byHand}
                        branches={branches}
                        branch={repository.default_branch}
                        manages={can.manage}
                        onDone={() => setDeploying(false)}
                    />
                )}
            </Dialog>
        </AppLayout>
    );
}

function DeployForm({
    url,
    environments,
    branches,
    branch,
    manages,
    onDone,
}: {
    url: string;
    environments: EnvironmentInfo[];
    branches: string[];
    branch: string;
    manages: boolean;
    onDone: () => void;
}) {
    const form = useForm({ environment: environments[0].name, ref: branch });
    const chosen = environments.find((one) => one.name === form.data.environment)!;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(url);
    };

    return (
        <DialogContent>
            <form onSubmit={submit} className="grid gap-4">
                <DialogHeader>
                    <DialogTitle>Deploy</DialogTitle>
                    <DialogDescription>
                        A commit that is in what goes there by itself, or that was there before. The pipeline and the scan count here too.
                    </DialogDescription>
                </DialogHeader>
                <div className="grid gap-2">
                    <Label htmlFor="environment">Where</Label>
                    <Select value={form.data.environment} onValueChange={(value) => form.setData('environment', value)}>
                        <SelectTrigger id="environment">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {environments.map((one) => (
                                <SelectItem key={one.name} value={one.name}>
                                    {one.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <p className="text-muted-foreground text-xs">
                        {chosen.approval
                            ? manages
                                ? 'It asks for an approval, and yours is this one.'
                                : 'An owner or a maintainer has to say yes before it goes.'
                            : `Comes from: ${chosen.comes_from}`}
                    </p>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="ref">Branch, tag or commit</Label>
                    <Input
                        id="ref"
                        list="branches"
                        value={form.data.ref}
                        onChange={(event) => form.setData('ref', event.target.value)}
                        className="font-mono"
                        autoComplete="off"
                        required
                    />
                    <datalist id="branches">
                        {branches.map((name) => (
                            <option key={name} value={name} />
                        ))}
                    </datalist>
                    <InputError message={form.errors.ref ?? form.errors.environment} />
                </div>
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onDone}>
                        Cancel
                    </Button>
                    <Button disabled={form.processing}>Deploy</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    );
}
