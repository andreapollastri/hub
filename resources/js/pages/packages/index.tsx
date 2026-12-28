import { CodeBlock } from '@/components/code-block';
import InputError from '@/components/input-error';
import { EcosystemBadge, PackageState } from '@/components/packages';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { plural, timeAgo, urls } from '@/lib/hub';
import { cn } from '@/lib/utils';
import { type BreadcrumbItem } from '@/types';
import { type PackageRules, type PackageSummary, type RegistryInfo } from '@/types/hub';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Plus, Search, ShieldCheck } from 'lucide-react';
import { type FormEventHandler, useState } from 'react';

type Tab = 'private' | 'mirrored' | 'review';

interface Props {
    tab: Tab;
    search: string;
    packages: PackageSummary[];
    pages: { current: number; last: number; total: number };
    counts: Record<Tab, number>;
    registry: RegistryInfo;
    rules: PackageRules;
    repositories: { id: number; label: string }[];
    can: { admin: boolean };
}

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Packages', href: urls.packages() }];

const tabs: { id: Tab; label: string }[] = [
    { id: 'private', label: 'Private' },
    { id: 'mirrored', label: 'Mirrored' },
    { id: 'review', label: 'Needs review' },
];

const empty: Record<Tab, string> = {
    private: 'No private packages yet. Publish a repository as a Composer package, or a build with npm publish.',
    mirrored: 'Nothing is mirrored yet. A public package is copied here the first time a project asks this registry for it.',
    review: 'Nothing waits for a decision.',
};

/** What the rules do, in the words of somebody who only wants to know why an install behaves the way it does. */
function rulesSummary(rules: PackageRules): string[] {
    return [
        rules.cooldown_days > 0 ? `New releases wait ${plural(rules.cooldown_days, 'day', 'days')}` : 'New releases are served at once',
        rules.advisories === 'off' ? 'Advisories do not block' : `Advisories block from ${rules.advisories}`,
        rules.scan === 'off' ? 'Scan findings do not block' : `Scan findings block from ${rules.scan}`,
        rules.new_packages === 'review' ? 'New packages wait for an administrator' : 'New packages are mirrored on first request',
        ...(rules.direct.length > 0 ? [`${plural(rules.direct.length, 'name goes', 'names go')} direct, without these rules`] : []),
    ];
}

export default function PackagesIndex({ tab, search, packages, pages, counts, registry, rules, repositories, can }: Props) {
    const [query, setQuery] = useState(search);
    const form = useForm({ repository: '' });

    const visit = (params: Record<string, string | number>) =>
        router.get(urls.packages(), params, { preserveState: true, preserveScroll: true, replace: true });

    const submitSearch: FormEventHandler = (event) => {
        event.preventDefault();
        visit({ tab, ...(query.trim() ? { q: query.trim() } : {}) });
    };

    const publish: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(urls.packages());
    };

    const composerSetup = `composer config repositories.hub composer ${registry.composer}\ncomposer config repositories.packagist.org false\ncomposer config --global --auth http-basic.${registry.host} token YOUR_ACCESS_TOKEN`;
    const npmSetup = `npm config set registry ${registry.npm} --location=project\nnpm config set //${registry.npm.replace(/^https?:\/\//, '')}:_authToken YOUR_ACCESS_TOKEN`;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Packages" />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Packages</h1>
                        <p className="text-muted-foreground max-w-3xl text-sm">
                            A private registry for Composer and npm: the packages of your projects, and a mirror of the public ones they depend on. A
                            public package is copied here the first time a project asks for it, and no version is served before the rules allowed it
                            and its archive was scanned.
                        </p>
                    </div>
                    <div className="flex gap-2">
                        <Button variant="outline" asChild>
                            <Link href={urls.packageRules()}>
                                <ShieldCheck />
                                Rules
                            </Link>
                        </Button>
                        <Dialog>
                            <DialogTrigger asChild>
                                <Button>
                                    <Plus />
                                    Add package
                                </Button>
                            </DialogTrigger>
                            <DialogContent className="sm:max-w-xl">
                                <DialogHeader>
                                    <DialogTitle>Add a private package</DialogTitle>
                                    <DialogDescription>Only the members of its project can install it.</DialogDescription>
                                </DialogHeader>
                                <form onSubmit={publish} className="grid gap-3">
                                    <Label htmlFor="package-repository">Composer: publish a repository</Label>
                                    <p className="text-muted-foreground -mt-2 text-sm">
                                        The repository needs a composer.json with a name. Its tags become the versions, its branches the development
                                        versions, and every push keeps them up to date.
                                    </p>
                                    {repositories.length === 0 ? (
                                        <p className="text-muted-foreground text-sm">
                                            There is no repository you manage that is not a package already.
                                        </p>
                                    ) : (
                                        <div className="flex gap-2">
                                            <Select value={form.data.repository} onValueChange={(value) => form.setData('repository', value)}>
                                                <SelectTrigger id="package-repository" className="flex-1">
                                                    <SelectValue placeholder="Choose a repository" />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {repositories.map((repository) => (
                                                        <SelectItem key={repository.id} value={String(repository.id)}>
                                                            {repository.label}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            <Button disabled={form.processing || form.data.repository === ''}>Publish</Button>
                                        </div>
                                    )}
                                    <InputError message={form.errors.repository} />
                                </form>
                                <div className="grid gap-3 border-t pt-4">
                                    <Label>npm: publish from your machine or a pipeline</Label>
                                    <p className="text-muted-foreground -mt-2 text-sm">
                                        The name needs a scope that is reserved in the rules, such as @acme/ui-kit. Set{' '}
                                        <span className="font-mono">repository</span> in its package.json to the address of its repository on this
                                        server: the package goes into the project of that repository.
                                    </p>
                                    <div className="bg-muted overflow-x-auto rounded-md">
                                        <CodeBlock numbers={false} language="bash" code={`npm publish --registry ${registry.npm}`} />
                                    </div>
                                </div>
                                <DialogFooter />
                            </DialogContent>
                        </Dialog>
                    </div>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="bg-muted inline-flex rounded-lg p-1">
                        {tabs.map(({ id, label }) => (
                            <button
                                key={id}
                                type="button"
                                onClick={() => visit({ tab: id })}
                                aria-current={tab === id ? 'page' : undefined}
                                className={cn(
                                    'rounded-md px-3 py-1.5 text-sm font-medium transition-colors',
                                    tab === id ? 'bg-background text-foreground shadow-xs' : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {label}
                                <span className="text-muted-foreground ml-1.5 tabular-nums">{counts[id]}</span>
                            </button>
                        ))}
                    </div>
                    <form onSubmit={submitSearch} className="relative w-full sm:w-72">
                        <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2" />
                        <Input
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder="Find a package"
                            aria-label="Find a package"
                            className="pl-8"
                        />
                    </form>
                </div>

                <Card className="py-0">
                    <CardContent className="p-0">
                        {packages.length === 0 ? (
                            <p className="text-muted-foreground p-6 text-sm">{search ? `No package matches “${search}”.` : empty[tab]}</p>
                        ) : (
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead className="pl-6">Package</TableHead>
                                        <TableHead>Latest</TableHead>
                                        <TableHead>{tab === 'private' ? 'Source' : 'First asked by'}</TableHead>
                                        <TableHead className="text-right">Versions</TableHead>
                                        <TableHead className="text-right">Installs, 30 days</TableHead>
                                        <TableHead>State</TableHead>
                                        <TableHead className="pr-6">{tab === 'private' ? 'Updated' : 'Synced'}</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {packages.map((pkg) => (
                                        <TableRow key={pkg.id}>
                                            <TableCell className="max-w-80 pl-6">
                                                <div className="flex items-center gap-2">
                                                    <Link href={pkg.url} className="truncate font-mono text-sm font-medium hover:underline">
                                                        {pkg.name}
                                                    </Link>
                                                    <EcosystemBadge ecosystem={pkg.ecosystem} />
                                                </div>
                                                {pkg.description && <p className="text-muted-foreground truncate text-xs">{pkg.description}</p>}
                                            </TableCell>
                                            <TableCell className="font-mono text-sm">{pkg.latest ?? '—'}</TableCell>
                                            <TableCell className="text-sm whitespace-nowrap">
                                                {pkg.source ? (
                                                    <>
                                                        {pkg.source.project}
                                                        {pkg.source.repository ? ` / ${pkg.source.repository}` : ''}
                                                    </>
                                                ) : (
                                                    (pkg.requested_by ?? '—')
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right text-sm tabular-nums">
                                                {pkg.kind === 'mirror' ? (
                                                    <span title={`${pkg.stored_count} stored here, ${pkg.versions_count} on the public registry`}>
                                                        {pkg.stored_count}
                                                        <span className="text-muted-foreground"> / {pkg.versions_count}</span>
                                                    </span>
                                                ) : (
                                                    pkg.versions_count
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right text-sm tabular-nums">{pkg.installs.toLocaleString('en')}</TableCell>
                                            <TableCell>
                                                <PackageState pkg={pkg} />
                                            </TableCell>
                                            <TableCell className="text-muted-foreground pr-6 text-sm whitespace-nowrap">
                                                {timeAgo(pkg.synced_at)}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        )}
                    </CardContent>
                </Card>

                {pages.last > 1 && (
                    <div className="flex items-center justify-between text-sm">
                        <span className="text-muted-foreground">
                            Page {pages.current} of {pages.last}, {plural(pages.total, 'package', 'packages')}
                        </span>
                        <div className="flex gap-2">
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={pages.current <= 1}
                                onClick={() => visit({ tab, page: pages.current - 1, ...(search ? { q: search } : {}) })}
                            >
                                Previous
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={pages.current >= pages.last}
                                onClick={() => visit({ tab, page: pages.current + 1, ...(search ? { q: search } : {}) })}
                            >
                                Next
                            </Button>
                        </div>
                    </div>
                )}

                <p className="text-muted-foreground text-sm">
                    {rulesSummary(rules).join(' · ')}.{' '}
                    <Link href={urls.packageRules()} className="text-foreground underline underline-offset-4">
                        {can.admin ? 'Change the rules' : 'Read the rules'}
                    </Link>
                </p>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Use the registry</CardTitle>
                        <CardDescription>
                            Once per project. The token is an{' '}
                            <Link href={urls.tokens()} className="text-foreground underline underline-offset-4">
                                access token
                            </Link>{' '}
                            of your account. With Packagist turned off in the project, every package comes through this server.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        {[
                            ['Composer', 'The first two lines write to the composer.json of the project: commit them.', composerSetup],
                            ['npm', 'The first line writes an .npmrc in the project: commit it. The token stays on your machine.', npmSetup],
                        ].map(([name, note, code]) => (
                            <div key={name} className="grid gap-1.5">
                                <p className="text-sm">
                                    <span className="font-medium">{name}</span> <span className="text-muted-foreground">{note}</span>
                                </p>
                                <div className="bg-muted overflow-x-auto rounded-md">
                                    <CodeBlock numbers={false} language="bash" code={code} />
                                </div>
                            </div>
                        ))}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
