import { AuditEvents, Pager } from '@/components/audit-events';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type AuditEventInfo, type Option, type ProjectInfo } from '@/types/hub';
import { Head, router } from '@inertiajs/react';
import { Download } from 'lucide-react';

interface Filters {
    action: string;
    person: string;
}

interface Props {
    project: ProjectInfo;
    events: AuditEventInfo[];
    previous: string | null;
    next: string | null;
    filters: Filters;
    actions: Option[];
    people: Option[];
    days: number;
}

// Radix has no empty value for an item
const ALL = 'all';

function Filter({ id, label, all, value, options, onChange }: FilterProps) {
    return (
        <div className="grid w-full gap-2 sm:w-56">
            <Label htmlFor={id}>{label}</Label>
            <Select value={value || ALL} onValueChange={(picked) => onChange(picked === ALL ? '' : picked)}>
                <SelectTrigger id={id}>
                    <SelectValue />
                </SelectTrigger>
                <SelectContent>
                    <SelectItem value={ALL}>{all}</SelectItem>
                    {options.map((option) => (
                        <SelectItem key={option.value} value={option.value}>
                            {option.label}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );
}

interface FilterProps {
    id: string;
    label: string;
    all: string;
    value: string;
    options: Option[];
    onChange: (value: string) => void;
}

export default function ProjectAudit({ project, events, previous, next, filters, actions, people, days }: Props) {
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Projects', href: urls.projects() },
        { title: project.name, href: urls.project(project.slug) },
        { title: 'Security log', href: urls.audit(project.slug) },
    ];

    const chosen = (changes: Partial<Filters> = {}) => Object.fromEntries(Object.entries({ ...filters, ...changes }).filter(([, value]) => value));
    const filter = (changes: Partial<Filters>) => router.get(urls.audit(project.slug), chosen(changes), { preserveState: true });
    const query = new URLSearchParams(chosen()).toString();

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Security log · ${project.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">Security log</h1>
                    <p className="text-muted-foreground max-w-3xl text-sm">
                        Who read and changed what is in {project.name}, and where they came from. Only its owners see this page
                        {days > 0 ? `, and Hub keeps the lines for ${days} days` : ''}. Clones and fetches have one line an hour for each person and
                        repository.
                    </p>
                </div>

                <div className="flex flex-wrap items-end gap-4">
                    <Filter
                        id="audit-action"
                        label="What"
                        all="Everything"
                        value={filters.action}
                        options={actions}
                        onChange={(action) => filter({ action })}
                    />
                    <Filter
                        id="audit-person"
                        label="Who"
                        all="Everybody"
                        value={filters.person}
                        options={people}
                        onChange={(person) => filter({ person })}
                    />
                    <Button variant="outline" asChild>
                        <a href={`${urls.audit(project.slug)}.csv${query ? `?${query}` : ''}`}>
                            <Download />
                            Download as CSV
                        </a>
                    </Button>
                </div>

                {events.length === 0 ? (
                    <p className="text-muted-foreground text-sm">Nothing to show.</p>
                ) : (
                    <>
                        <AuditEvents events={events} withPeople />
                        <Pager previous={previous} next={next} />
                    </>
                )}
            </div>
        </AppLayout>
    );
}
