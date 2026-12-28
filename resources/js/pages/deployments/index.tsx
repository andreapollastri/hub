import { Decision, EnvironmentCard } from '@/components/deployment';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { timeAgo, urls } from '@/lib/hub';
import { type DeploymentSummary, type EnvironmentInfo, type Option } from '@/types/hub';
import { Head, Link, router } from '@inertiajs/react';

interface Props {
    repositories: { project: { name: string; slug: string }; name: string; slug: string; environments: EnvironmentInfo[] }[];
    waiting: (DeploymentSummary & { repository: string; mine: boolean })[];
    projects: Option[];
    project: string | null;
}

// Radix has no empty value for an item
const ALL = 'all';

export default function Deployments({ repositories, waiting, projects, project }: Props) {
    return (
        <AppLayout breadcrumbs={[{ title: 'Deployments', href: '/deployments' }]}>
            <Head title="Deployments" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Deployments</h1>
                        <p className="text-muted-foreground max-w-2xl text-sm">
                            Where the code of your projects runs, and which commit. A commit goes out when its pipeline passed and the scan found
                            nothing serious.
                        </p>
                    </div>
                    {projects.length > 1 && (
                        <div className="grid w-full gap-2 sm:w-56">
                            <Label htmlFor="project">Project</Label>
                            <Select
                                value={project ?? ALL}
                                onValueChange={(value) =>
                                    router.get('/deployments', value === ALL ? {} : { project: value }, { preserveState: true })
                                }
                            >
                                <SelectTrigger id="project">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={ALL}>All of yours</SelectItem>
                                    {projects.map((option) => (
                                        <SelectItem key={option.value} value={option.value}>
                                            {option.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    )}
                </div>

                {waiting.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Waiting for an approval</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ul className="divide-y">
                                {waiting.map((deployment) => (
                                    <li
                                        key={`${deployment.repository}#${deployment.number}`}
                                        className="flex flex-wrap items-center justify-between gap-x-6 gap-y-2 py-3 first:pt-0 last:pb-0"
                                    >
                                        <div className="min-w-0 flex-1 basis-64">
                                            <Link
                                                href={`/projects/${deployment.repository}/deployments/${deployment.number}`}
                                                className="block truncate text-sm font-medium underline-offset-4 hover:underline"
                                            >
                                                {deployment.commit.subject || deployment.commit.short}
                                            </Link>
                                            <p className="text-muted-foreground text-xs">
                                                {deployment.repository} to {deployment.environment}
                                                {deployment.by && `, by ${deployment.by}`}, {timeAgo(deployment.created_at)}
                                            </p>
                                        </div>
                                        <Decision deployment={deployment} base={`/projects/${deployment.repository}`} canDecide={deployment.mine} />
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}

                {repositories.length === 0 ? (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Nothing is deployed from here yet</CardTitle>
                            <CardDescription>
                                An environment is a few lines of <span className="font-mono text-[13px]">.hub.yml</span>, and an application on a
                                server with Cipi.{' '}
                                <a href={urls.docs('deployments')} className="underline underline-offset-4">
                                    How to begin
                                </a>
                                .
                            </CardDescription>
                        </CardHeader>
                    </Card>
                ) : (
                    repositories.map((repository) => (
                        <section key={`${repository.project.slug}/${repository.slug}`} className="grid gap-3">
                            <h2 className="text-lg font-semibold tracking-tight">
                                <Link
                                    href={urls.deployments(repository.project.slug, repository.slug)}
                                    className="underline-offset-4 hover:underline"
                                >
                                    <span className="text-muted-foreground font-normal">{repository.project.name} / </span>
                                    {repository.name}
                                </Link>
                            </h2>
                            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3">
                                {repository.environments.map((environment) => (
                                    <EnvironmentCard
                                        key={environment.name}
                                        // Waiting ones have their answers at the top of the page
                                        environment={environment}
                                        base={urls.repository(repository.project.slug, repository.slug)}
                                        can={{ write: false, manage: false }}
                                    />
                                ))}
                            </div>
                        </section>
                    ))
                )}
            </div>
        </AppLayout>
    );
}
