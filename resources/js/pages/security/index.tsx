import { Findings, SeverityCounts } from '@/components/security';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { type FindingsPage, type Option } from '@/types/hub';
import { Head, router } from '@inertiajs/react';

interface Props extends FindingsPage {
    projects: Option[];
    project: string | null;
}

// Radix has no empty value for an item
const ALL = 'all';

export default function Security({ projects, project, ...page }: Props) {
    return (
        <AppLayout breadcrumbs={[{ title: 'Security', href: '/security' }]}>
            <Head title="Security" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Security</h1>
                        <p className="text-muted-foreground max-w-2xl text-sm">
                            Secrets, vulnerable dependencies and risky code in the default branch of your repositories. Hub looks after every push,
                            and every night.
                        </p>
                    </div>
                    {projects.length > 1 && (
                        <div className="grid w-full gap-2 sm:w-56">
                            <Label htmlFor="project">Project</Label>
                            <Select
                                value={project ?? ALL}
                                onValueChange={(value) => router.get('/security', value === ALL ? {} : { project: value }, { preserveState: true })}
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
                <SeverityCounts severities={page.severities} />
                <Findings
                    {...page}
                    url="/security"
                    query={{ project: project ?? '' }}
                    nothing={page.filters.state === 'open' ? 'Nothing to look at.' : 'None.'}
                />
            </div>
        </AppLayout>
    );
}
