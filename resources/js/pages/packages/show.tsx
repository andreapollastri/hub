import { CodeBlock } from '@/components/code-block';
import InputError from '@/components/input-error';
import { cooldownLabel, EcosystemBadge, PackageState, SeverityBadge, VerdictBadge } from '@/components/packages';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { formatBytes, formatDate, plural, timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import {
    type PackageAdvisory,
    type PackageDetail,
    type PackageEventRow,
    type PackageRules,
    type PackageVersionRow,
    type RegistryInfo,
} from '@/types/hub';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { ChevronDown, ChevronRight, ExternalLink, MoreHorizontal, RefreshCw, Search, TriangleAlert } from 'lucide-react';
import { type FormEventHandler, Fragment, useState } from 'react';

interface Props {
    package: PackageDetail;
    versions: PackageVersionRow[];
    versions_total: number;
    version_search: string;
    advisories: PackageAdvisory[];
    events: PackageEventRow[];
    rules: PackageRules;
    registry: RegistryInfo;
    /** The other projects of the reader, to share a private package with. */
    projects: { id: number; name: string }[];
    can: { admin: boolean; manage: boolean };
}

const actions: Record<string, string> = {
    mirrored: 'Mirrored on first request',
    requested: 'Asked for; waits for an administrator',
    refused: 'Download refused',
    flagged: 'Flagged by the scan',
    retagged: 'Changed on the public registry',
    approved: 'Approved',
    blocked: 'Blocked',
    cleared: 'Given back to the rules',
    cooldown: 'Waiting time changed',
    published: 'Published',
    released: 'Published without waiting for its pipeline',
    gated: 'Rule changed',
    shared: 'Projects changed',
    removed: 'Removed',
};

function scanLabel(version: PackageVersionRow, isPrivate: boolean) {
    if (isPrivate) {
        return <span className="text-muted-foreground">Your own code</span>;
    }

    if (version.risk) {
        return (
            <SeverityBadge
                severity={version.risk}
                label={`${version.risk[0].toUpperCase()}${version.risk.slice(1)}: ${plural(version.findings.length, 'finding', 'findings')}`}
            />
        );
    }

    if (version.scanned_at) {
        return <span className="text-emerald-600 dark:text-emerald-400">Clean</span>;
    }

    return <span className="text-muted-foreground">On first install</span>;
}

/** How long the new releases of this package wait. Everybody sees it, administrators change it. */
function WaitingTime({ pkg, cooldown, admin }: { pkg: PackageDetail; cooldown: NonNullable<PackageDetail['cooldown']>; admin: boolean }) {
    const { own, usual, trusted } = cooldown;
    const form = useForm<{ mode: 'rules' | 'none' | 'own'; days: number }>({
        mode: own === null ? 'rules' : own === 0 ? 'none' : 'own',
        days: own || usual || 3,
    });
    const days = own ?? usual;
    const source = own !== null ? 'set for this package' : trusted ? 'its name is on the trusted list' : 'the rule of this server';
    const errors = form.errors as Record<string, string | undefined>;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.transform((data) => ({ days: data.mode === 'rules' ? null : data.mode === 'none' ? 0 : data.days }) as unknown as typeof data);
        form.post(`/packages/${pkg.id}/cooldown`, { preserveScroll: true });
    };

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">Waiting time for new releases</CardTitle>
                <CardDescription>
                    {days === 0
                        ? `A new release is served at once: ${source}.`
                        : `A new release is served ${plural(days, 'day', 'days')} after it was published: ${source}. Poisoned releases are mostly found and removed before that.`}
                </CardDescription>
            </CardHeader>
            {admin && (
                <CardContent>
                    <form onSubmit={submit} className="flex flex-wrap items-center gap-2">
                        <Label htmlFor="waiting" className="sr-only">
                            Waiting time
                        </Label>
                        <Select value={form.data.mode} onValueChange={(mode) => form.setData('mode', mode as typeof form.data.mode)}>
                            <SelectTrigger id="waiting" className="w-full sm:w-64">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="rules">As the rules say ({cooldownLabel(usual).toLowerCase()})</SelectItem>
                                <SelectItem value="none">No waiting for this package</SelectItem>
                                <SelectItem value="own">Its own number of days</SelectItem>
                            </SelectContent>
                        </Select>
                        {form.data.mode === 'own' && (
                            <>
                                <Input
                                    type="number"
                                    min={1}
                                    max={90}
                                    required
                                    value={form.data.days}
                                    onChange={(e) => form.setData('days', Number(e.target.value))}
                                    aria-label="Days"
                                    className="w-20"
                                />
                                <span className="text-muted-foreground text-sm">days</span>
                            </>
                        )}
                        <Button type="submit" variant="outline" disabled={form.processing}>
                            Save
                        </Button>
                    </form>
                    <InputError message={errors.days} className="mt-2" />
                </CardContent>
            )}
        </Card>
    );
}

/** Who installs a private package, and when a new version comes out. */
function PrivateRules({ pkg, projects, manage }: { pkg: PackageDetail; projects: Props['projects']; manage: boolean }) {
    const [project, setProject] = useState('');
    const free = projects.filter((candidate) => !pkg.shared_with.some((shared) => shared.id === candidate.id));
    const composer = pkg.ecosystem === 'composer';
    const options = { preserveScroll: true };

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">Who installs it</CardTitle>
                <CardDescription>The members, the pipelines and the servers of these projects.</CardDescription>
            </CardHeader>
            <CardContent className="grid gap-4 text-sm">
                <ul className="divide-y">
                    <li className="py-2 first:pt-0">
                        {pkg.source?.project} <span className="text-muted-foreground">· its project</span>
                    </li>
                    {pkg.shared_with.map((shared) => (
                        <li key={shared.id} className="flex items-center justify-between gap-3 py-2">
                            {shared.name}
                            {manage && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    aria-label={`Stop sharing with ${shared.name}`}
                                    onClick={() => router.delete(`/packages/${pkg.id}/projects/${shared.id}`, options)}
                                >
                                    Remove
                                </Button>
                            )}
                        </li>
                    ))}
                </ul>
                {manage && free.length > 0 && (
                    <form
                        className="flex flex-wrap gap-2"
                        onSubmit={(event) => {
                            event.preventDefault();
                            router.post(`/packages/${pkg.id}/projects`, { project }, { ...options, onSuccess: () => setProject('') });
                        }}
                    >
                        <Select value={project} onValueChange={setProject}>
                            <SelectTrigger aria-label="Another project" className="w-full sm:w-64">
                                <SelectValue placeholder="Another project" />
                            </SelectTrigger>
                            <SelectContent>
                                {free.map((candidate) => (
                                    <SelectItem key={candidate.id} value={String(candidate.id)}>
                                        {candidate.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        <Button type="submit" variant="outline" disabled={project === ''}>
                            Share
                        </Button>
                    </form>
                )}
                <label className="flex items-start gap-3 border-t pt-4">
                    <Checkbox
                        checked={pkg.gated}
                        disabled={!manage}
                        onCheckedChange={(checked) => router.post(`/packages/${pkg.id}/gate`, { gated: checked === true }, options)}
                        className="mt-0.5"
                    />
                    <span className="grid gap-0.5">
                        <span className="font-medium">
                            {composer ? 'New versions wait for their pipeline' : 'Only pipelines publish new versions'}
                        </span>
                        <span className="text-muted-foreground">
                            {composer
                                ? 'A tag becomes a version when a pipeline of its commit has passed. The versions that are out stay out.'
                                : 'npm publish works in a step of a pipeline of the project, and not from a computer.'}
                        </span>
                    </span>
                </label>
            </CardContent>
        </Card>
    );
}

export default function PackageShow({ package: pkg, versions, versions_total, version_search, advisories, events, registry, projects, can }: Props) {
    const [query, setQuery] = useState(version_search);
    const [open, setOpen] = useState<string | null>(null);
    const isPrivate = pkg.kind === 'private';

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Packages', href: urls.packages() },
        { title: isPrivate ? 'Private' : 'Mirrored', href: urls.packages(isPrivate ? 'private' : 'mirrored') },
        { title: pkg.name, href: pkg.url },
    ];

    const post = (path: string, data: Record<string, string> = {}) => router.post(`/packages/${pkg.id}${path}`, data, { preserveScroll: true });

    const decide = (version: string, action: string) => {
        let note = '';

        if (action === 'approve' || action === 'block') {
            const answer = window.prompt(
                action === 'approve'
                    ? `Why is ${pkg.name} ${version} safe to serve? The note is kept in the history.`
                    : `Why block ${pkg.name} ${version}?`,
                '',
            );

            if (answer === null) {
                return;
            }

            note = answer;
        }

        if (action === 'release' && !window.confirm(`Publish ${pkg.name} ${version} without a pipeline that passed?`)) {
            return;
        }

        if (action === 'delete' && !window.confirm(`Remove ${pkg.name} ${version}? Projects that have it in their lock file will fail to install.`)) {
            return;
        }

        post('/versions', { version, action, note });
    };

    const remove = () => {
        const warning = isPrivate
            ? `Stop serving ${pkg.name}? Projects that depend on it will fail to install. ${pkg.source?.repository ? 'The repository is not touched.' : 'Its archives are deleted.'}`
            : `Delete the mirror of ${pkg.name}? Its stored archives and scan results go with it. It is mirrored again the next time a project asks for it.`;

        if (window.confirm(warning)) {
            router.delete(`/packages/${pkg.id}`);
        }
    };

    const submitSearch: FormEventHandler = (event) => {
        event.preventDefault();
        router.get(pkg.url, query.trim() ? { version: query.trim() } : {}, { preserveState: true, preserveScroll: true, replace: true });
    };

    const setup =
        pkg.ecosystem === 'composer'
            ? `composer config repositories.hub composer ${registry.composer}\n${pkg.install}`
            : `npm install ${pkg.name} --registry ${registry.npm}`;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${pkg.name} · Packages`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="font-mono text-2xl font-semibold tracking-tight break-all">{pkg.name}</h1>
                            <EcosystemBadge ecosystem={pkg.ecosystem} />
                            <PackageState pkg={pkg} />
                        </div>
                        {pkg.description && <p className="text-muted-foreground mt-1 max-w-3xl text-sm">{pkg.description}</p>}
                        <p className="text-muted-foreground mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                            {pkg.latest && <span>Latest {pkg.latest}</span>}
                            <span>
                                {isPrivate
                                    ? plural(pkg.versions_count, 'version', 'versions')
                                    : `${pkg.stored_count} of ${plural(pkg.versions_count, 'version', 'versions')} stored here`}
                            </span>
                            <span>{plural(pkg.installs, 'install', 'installs')} in 30 days</span>
                            {pkg.source && (
                                <span>
                                    From{' '}
                                    {pkg.source.repository_slug ? (
                                        <Link
                                            href={urls.repository(pkg.source.project_slug, pkg.source.repository_slug)}
                                            className="text-foreground underline underline-offset-4"
                                        >
                                            {pkg.source.project} / {pkg.source.repository}
                                        </Link>
                                    ) : (
                                        pkg.source.project
                                    )}
                                </span>
                            )}
                            {!isPrivate && pkg.requested_by && <span>First asked for by {pkg.requested_by}</span>}
                            {!isPrivate && <span>Checked {timeAgo(pkg.checked_at)}</span>}
                            {pkg.upstream && (
                                <a
                                    href={pkg.upstream}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="text-foreground inline-flex items-center gap-1 underline underline-offset-4"
                                >
                                    Public page <ExternalLink className="size-3" />
                                </a>
                            )}
                        </p>
                    </div>
                    {can.manage && (
                        <div className="flex flex-wrap gap-2">
                            {!isPrivate && pkg.status === 'requested' && (
                                <Button onClick={() => post('/status', { status: 'active' })}>Approve package</Button>
                            )}
                            {!isPrivate && pkg.status === 'blocked' && (
                                <Button variant="outline" onClick={() => post('/status', { status: 'active' })}>
                                    Unblock package
                                </Button>
                            )}
                            {(!isPrivate || pkg.ecosystem === 'composer') && (
                                <Button variant="outline" onClick={() => post('/sync')}>
                                    <RefreshCw />
                                    {isPrivate ? 'Read the repository again' : 'Sync now'}
                                </Button>
                            )}
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button variant="outline" size="icon" aria-label="More actions">
                                        <MoreHorizontal />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    {!isPrivate && pkg.status !== 'blocked' && (
                                        <DropdownMenuItem onSelect={() => post('/status', { status: 'blocked' })}>
                                            Block every version
                                        </DropdownMenuItem>
                                    )}
                                    {!isPrivate && pkg.status !== 'blocked' && <DropdownMenuSeparator />}
                                    <DropdownMenuItem onSelect={remove}>
                                        {isPrivate ? 'Stop serving this package' : 'Delete this mirror'}
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>
                    )}
                </div>

                {pkg.status === 'requested' && (
                    <Alert>
                        <TriangleAlert />
                        <AlertTitle>Waiting for review</AlertTitle>
                        <AlertDescription>
                            The rules ask an administrator to approve a public package before it is mirrored. Until then no version of it is served.
                        </AlertDescription>
                    </Alert>
                )}
                {pkg.direct && (
                    <Alert>
                        <ExternalLink />
                        <AlertTitle>This package goes direct</AlertTitle>
                        <AlertDescription>
                            <p>
                                Its name is on the direct list of the{' '}
                                <Link href={urls.packageRules()} className="text-foreground underline underline-offset-4">
                                    rules
                                </Link>
                                : Composer and npm get it from the public registry, and nothing on this page holds a version back. What was stored
                                here before is kept, and is no longer used.
                            </p>
                        </AlertDescription>
                    </Alert>
                )}
                {pkg.error && (
                    <Alert>
                        <TriangleAlert />
                        <AlertTitle>The public registry could not be asked</AlertTitle>
                        <AlertDescription>{pkg.error} The versions that are stored here are still served.</AlertDescription>
                    </Alert>
                )}

                <div className="grid grid-cols-1 items-start gap-4 lg:grid-cols-3">
                    <div className="grid min-w-0 grid-cols-1 gap-4 lg:col-span-2">
                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">Install</CardTitle>
                                <CardDescription>
                                    {isPrivate
                                        ? 'With an access token of a person, a deploy token of a server, or the token every pipeline has.'
                                        : pkg.direct
                                          ? 'Asked to this registry, downloaded from the public one.'
                                          : 'Served by this registry, not by the public one.'}
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <div className="bg-muted overflow-x-auto rounded-md">
                                    <CodeBlock numbers={false} language="bash" code={setup} />
                                </div>
                            </CardContent>
                        </Card>
                        {isPrivate && <PrivateRules pkg={pkg} projects={projects} manage={can.manage} />}
                        {pkg.cooldown && !pkg.direct && <WaitingTime pkg={pkg} cooldown={pkg.cooldown} admin={can.admin} />}
                    </div>
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Advisories</CardTitle>
                            <CardDescription>
                                {isPrivate
                                    ? 'Public advisories do not cover private packages.'
                                    : advisories.length === 0
                                      ? 'None are published for this package.'
                                      : `${plural(advisories.length, 'advisory is', 'advisories are')} published. The versions they apply to are marked below.`}
                            </CardDescription>
                        </CardHeader>
                        {advisories.length > 0 && (
                            <CardContent>
                                <ul className="max-h-64 divide-y overflow-y-auto text-sm">
                                    {advisories.map((advisory) => (
                                        <li key={advisory.key} className="py-2 first:pt-0 last:pb-0">
                                            <div className="flex items-start gap-2">
                                                <SeverityBadge severity={advisory.severity} />
                                                {advisory.link ? (
                                                    <a href={advisory.link} target="_blank" rel="noreferrer" className="min-w-0 hover:underline">
                                                        {advisory.title}
                                                    </a>
                                                ) : (
                                                    <span className="min-w-0">{advisory.title}</span>
                                                )}
                                            </div>
                                            <p className="text-muted-foreground mt-1 font-mono text-xs break-all">{advisory.affected}</p>
                                        </li>
                                    ))}
                                </ul>
                            </CardContent>
                        )}
                    </Card>
                </div>

                <Card>
                    <CardHeader className="flex flex-row flex-wrap items-start justify-between gap-3">
                        <div>
                            <CardTitle className="text-base">Versions</CardTitle>
                            <CardDescription>
                                {isPrivate
                                    ? pkg.ecosystem === 'composer'
                                        ? 'Tags are versions, branches are development versions.'
                                        : 'What npm publish sent.'
                                    : `The newest of the ${versions_total.toLocaleString('en')} versions on the public registry, and every version somebody installed. An archive is fetched and scanned the first time it is installed.`}
                            </CardDescription>
                        </div>
                        {versions_total > 20 && (
                            <form onSubmit={submitSearch} className="relative w-full sm:w-56">
                                <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
                                <Input
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                    placeholder="Find a version"
                                    aria-label="Find a version"
                                    className="pl-8"
                                />
                            </form>
                        )}
                    </CardHeader>
                    <CardContent className="p-0">
                        {versions.length === 0 ? (
                            <p className="text-muted-foreground px-6 pb-6 text-sm">
                                {version_search ? `No version matches “${version_search}”.` : 'No versions yet.'}
                            </p>
                        ) : (
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="pl-6">Version</TableHead>
                                        <TableHead>Released</TableHead>
                                        <TableHead>State</TableHead>
                                        <TableHead>Scan</TableHead>
                                        <TableHead className="text-right">Installs</TableHead>
                                        <TableHead className="pr-6" />
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {versions.map((version) => {
                                        const expandable = version.findings.length > 0 || version.note !== null;
                                        const expanded = open === version.version;

                                        return (
                                            <Fragment key={version.version}>
                                                <TableRow>
                                                    <TableCell className="pl-6">
                                                        <button
                                                            type="button"
                                                            disabled={!expandable}
                                                            onClick={() => setOpen(expanded ? null : version.version)}
                                                            aria-expanded={expandable ? expanded : undefined}
                                                            className="flex items-center gap-1.5 font-mono text-sm font-medium disabled:cursor-default"
                                                        >
                                                            {expandable ? (
                                                                expanded ? (
                                                                    <ChevronDown className="size-4" />
                                                                ) : (
                                                                    <ChevronRight className="size-4" />
                                                                )
                                                            ) : (
                                                                <span className="size-4" />
                                                            )}
                                                            {version.version}
                                                        </button>
                                                        <div className="mt-1 flex flex-wrap gap-1 pl-5.5">
                                                            {version.stored && !isPrivate && (
                                                                <Badge variant="secondary" className="text-[11px] font-normal">
                                                                    Stored{version.size ? `, ${formatBytes(version.size)}` : ''}
                                                                </Badge>
                                                            )}
                                                            {version.scripts && (
                                                                <Badge variant="secondary" className="text-[11px] font-normal">
                                                                    Install script
                                                                </Badge>
                                                            )}
                                                            {version.advisories.map((advisory) => (
                                                                <SeverityBadge
                                                                    key={advisory.key}
                                                                    severity={advisory.severity}
                                                                    label={advisory.cve ?? advisory.key}
                                                                />
                                                            ))}
                                                        </div>
                                                    </TableCell>
                                                    <TableCell className="text-muted-foreground text-sm whitespace-nowrap">
                                                        {version.released_at ? formatDate(version.released_at) : '—'}
                                                    </TableCell>
                                                    <TableCell className="max-w-sm">
                                                        <VerdictBadge status={version.verdict.status} />
                                                        {version.verdict.reason && (
                                                            <p className="text-muted-foreground mt-1 text-xs">{version.verdict.reason}</p>
                                                        )}
                                                    </TableCell>
                                                    <TableCell className="text-sm">{scanLabel(version, isPrivate)}</TableCell>
                                                    <TableCell className="text-right text-sm tabular-nums">
                                                        {version.downloads.toLocaleString('en')}
                                                    </TableCell>
                                                    <TableCell className="pr-6 text-right">
                                                        {isPrivate && can.manage && version.verdict.status === 'held' && (
                                                            <Button variant="outline" size="sm" onClick={() => decide(version.version, 'release')}>
                                                                Publish anyway
                                                            </Button>
                                                        )}
                                                        {((can.admin && !isPrivate) || (can.manage && isPrivate && pkg.ecosystem === 'npm')) && (
                                                            <DropdownMenu>
                                                                <DropdownMenuTrigger asChild>
                                                                    <Button variant="ghost" size="icon" aria-label={`Actions for ${version.version}`}>
                                                                        <MoreHorizontal />
                                                                    </Button>
                                                                </DropdownMenuTrigger>
                                                                <DropdownMenuContent align="end">
                                                                    {isPrivate ? (
                                                                        <DropdownMenuItem onSelect={() => decide(version.version, 'delete')}>
                                                                            Remove this version
                                                                        </DropdownMenuItem>
                                                                    ) : (
                                                                        <>
                                                                            {version.decision !== 'approved' && (
                                                                                <DropdownMenuItem onSelect={() => decide(version.version, 'approve')}>
                                                                                    Approve: serve it whatever the rules say
                                                                                </DropdownMenuItem>
                                                                            )}
                                                                            {version.decision !== 'blocked' && (
                                                                                <DropdownMenuItem onSelect={() => decide(version.version, 'block')}>
                                                                                    Block this version
                                                                                </DropdownMenuItem>
                                                                            )}
                                                                            {version.decision !== null && (
                                                                                <DropdownMenuItem onSelect={() => decide(version.version, 'clear')}>
                                                                                    Give it back to the rules
                                                                                </DropdownMenuItem>
                                                                            )}
                                                                            {version.stored && (
                                                                                <>
                                                                                    <DropdownMenuSeparator />
                                                                                    <DropdownMenuItem
                                                                                        onSelect={() => decide(version.version, 'refetch')}
                                                                                    >
                                                                                        Forget the stored archive and fetch it again
                                                                                    </DropdownMenuItem>
                                                                                </>
                                                                            )}
                                                                        </>
                                                                    )}
                                                                </DropdownMenuContent>
                                                            </DropdownMenu>
                                                        )}
                                                    </TableCell>
                                                </TableRow>
                                                {expanded && (
                                                    <TableRow className="bg-muted/40 hover:bg-muted/40">
                                                        <TableCell colSpan={6} className="px-6 py-4 whitespace-normal">
                                                            {version.decision && (
                                                                <p className="mb-3 text-sm">
                                                                    {version.decision === 'approved' ? 'Approved' : 'Blocked'} by{' '}
                                                                    {version.decided_by ?? 'an administrator'}
                                                                    {version.note ? `: ${version.note}` : '.'}
                                                                </p>
                                                            )}
                                                            <ul className="grid gap-3">
                                                                {version.findings.map((finding, index) => (
                                                                    <li key={index} className="text-sm">
                                                                        <div className="flex flex-wrap items-center gap-2">
                                                                            <SeverityBadge severity={finding.severity} />
                                                                            <span className="font-medium">{finding.title}</span>
                                                                            <span className="text-muted-foreground font-mono text-xs">
                                                                                {finding.rule}
                                                                            </span>
                                                                        </div>
                                                                        {finding.file && (
                                                                            <p className="text-muted-foreground mt-1 font-mono text-xs break-all">
                                                                                {finding.file}
                                                                                {finding.line ? `:${finding.line}` : ''}
                                                                            </p>
                                                                        )}
                                                                        {finding.excerpt && (
                                                                            <pre className="bg-background mt-1 overflow-x-auto rounded-md border px-3 py-2 font-mono text-xs">
                                                                                {finding.excerpt}
                                                                            </pre>
                                                                        )}
                                                                    </li>
                                                                ))}
                                                            </ul>
                                                        </TableCell>
                                                    </TableRow>
                                                )}
                                            </Fragment>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        )}
                    </CardContent>
                </Card>

                {events.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">History</CardTitle>
                            <CardDescription>Who asked for this package, what was refused and why, and who decided what.</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <ul className="divide-y text-sm">
                                {events.map((event, index) => (
                                    <li key={index} className="flex flex-wrap justify-between gap-x-4 gap-y-1 py-2 first:pt-0 last:pb-0">
                                        <span className="min-w-0">
                                            <span className="font-medium">{actions[event.action] ?? event.action}</span>
                                            {event.version && <span className="font-mono"> {event.version}</span>}
                                            {event.detail && <span className="text-muted-foreground">: {event.detail}</span>}
                                        </span>
                                        <span className="text-muted-foreground whitespace-nowrap">
                                            {event.user ? `${event.user}, ` : ''}
                                            {timeAgo(event.at)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
