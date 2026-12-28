import InputError from '@/components/input-error';
import { cooldownLabel, EcosystemBadge } from '@/components/packages';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { plural, timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type PackageCooldown, type PackageRules } from '@/types/hub';
import { Head, Link, useForm } from '@inertiajs/react';
import { type FormEventHandler, type ReactNode } from 'react';

interface Props {
    rules: PackageRules;
    cooldowns: PackageCooldown[];
    malware: { count: number; fetched_at: number | null };
    history: { detail: string | null; user: string | null; at: number | null }[];
    can: { admin: boolean };
}

type ListKey = 'reserved' | 'trusted' | 'direct' | 'denied' | 'allowed';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Packages', href: urls.packages() },
    { title: 'Rules', href: urls.packageRules() },
];

const lists: { key: ListKey; title: string; help: string; placeholder: string }[] = [
    {
        key: 'reserved',
        title: 'Reserved names',
        help: 'Your own names. They are never looked up on a public registry, so nobody can publish a public package under one of them and have it installed in your projects. npm packages can only be published here under a reserved name.',
        placeholder: 'acme/*\n@acme/*',
    },
    {
        key: 'trusted',
        title: 'Trusted names',
        help: 'Public packages that skip the waiting time for new releases and the rule about install scripts. Advisories and the scan still apply.',
        placeholder: 'laravel/*\nesbuild',
    },
    {
        key: 'direct',
        title: 'Direct names',
        help: 'Public packages that go around this server: Composer and npm download them from the public registry. Nothing is copied or scanned, and neither the waiting time nor the advisories hold a version back. Reserved and blocked names never go direct.',
        placeholder: 'vendor/huge-package\n@types/*',
    },
    {
        key: 'denied',
        title: 'Blocked names',
        help: 'Public packages that are never served, whatever their version.',
        placeholder: 'vendor/abandoned-package',
    },
    {
        key: 'allowed',
        title: 'Allowed names only',
        help: 'Leave empty to mirror any public package. With names here, only those are mirrored: everything else is answered as if it did not exist.',
        placeholder: '',
    },
];

function Row({ id, label, help, children }: { id: string; label: string; help: string; children: ReactNode }) {
    return (
        <div className="grid gap-2 sm:grid-cols-[1fr_14rem] sm:items-start sm:gap-6">
            <div>
                <Label htmlFor={id}>{label}</Label>
                <p className="text-muted-foreground mt-1 text-sm">{help}</p>
            </div>
            <div>{children}</div>
        </div>
    );
}

export default function PackagesRules({ rules, cooldowns, malware, history, can }: Props) {
    const form = useForm({
        ...rules,
        reserved: rules.reserved.join('\n'),
        trusted: rules.trusted.join('\n'),
        direct: rules.direct.join('\n'),
        denied: rules.denied.join('\n'),
        allowed: rules.allowed.join('\n'),
    });

    const locked = !can.admin;
    const errors = form.errors as Record<string, string | undefined>;

    const submit: FormEventHandler = (event) => {
        event.preventDefault();

        const names = (text: string) =>
            text
                .split(/[\s,]+/)
                .map((name) => name.trim())
                .filter(Boolean);

        form.transform((data) => ({
            ...data,
            reserved: names(data.reserved),
            trusted: names(data.trusted),
            direct: names(data.direct),
            denied: names(data.denied),
            allowed: names(data.allowed),
        }));
        form.put(urls.packageRules(), { preserveScroll: true });
    };

    const listError = (key: ListKey) => errors[key] ?? Object.entries(errors).find(([name]) => name.startsWith(key + '.'))?.[1];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Rules · Packages" />
            <form onSubmit={submit} className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">Rules</h1>
                    <p className="text-muted-foreground max-w-3xl text-sm">
                        What the registry serves from the public registries, and what it refuses. A version that is refused is left out of what
                        Composer and npm see, so they resolve to one that is served.
                        {locked && ' Administrators change these rules.'}
                    </p>
                </div>

                <fieldset disabled={locked} className="grid gap-6">
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Mirrors</CardTitle>
                            <CardDescription>Private packages are served whatever is chosen here.</CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-6">
                            <Row
                                id="composer-mirror"
                                label="Mirror packagist.org"
                                help="Off: the Composer registry answers for private packages only."
                            >
                                <label className="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        id="composer-mirror"
                                        checked={form.data.composer_mirror}
                                        onCheckedChange={(v) => form.setData('composer_mirror', v === true)}
                                    />
                                    Mirror Composer packages
                                </label>
                            </Row>
                            <Row id="npm-mirror" label="Mirror registry.npmjs.org" help="Off: the npm registry answers for private packages only.">
                                <label className="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        id="npm-mirror"
                                        checked={form.data.npm_mirror}
                                        onCheckedChange={(v) => form.setData('npm_mirror', v === true)}
                                    />
                                    Mirror npm packages
                                </label>
                            </Row>
                            <Row
                                id="new-packages"
                                label="A package nobody asked for before"
                                help="Mirrored at once, or listed under “Needs review” until an administrator approves it. Until then the project that asked gets nothing."
                            >
                                <Select
                                    value={form.data.new_packages}
                                    onValueChange={(v) => form.setData('new_packages', v as PackageRules['new_packages'])}
                                >
                                    <SelectTrigger id="new-packages">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="allow">Mirror it at once</SelectItem>
                                        <SelectItem value="review">Wait for an administrator</SelectItem>
                                    </SelectContent>
                                </Select>
                            </Row>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Releases</CardTitle>
                            <CardDescription>
                                Most poisoned releases are noticed and removed within days. A release that waits a few days here never reaches your
                                projects in that window.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-6">
                            <Row
                                id="cooldown"
                                label="Waiting time for new releases"
                                help="Days between the publication of a version and the moment it is served. 0 serves releases at once. A single package can wait more, less or not at all: open its page."
                            >
                                <div className="flex items-center gap-2">
                                    <Input
                                        id="cooldown"
                                        type="number"
                                        min={0}
                                        max={90}
                                        value={form.data.cooldown_days}
                                        onChange={(e) => form.setData('cooldown_days', Number(e.target.value))}
                                        className="w-24"
                                    />
                                    <span className="text-muted-foreground text-sm">days</span>
                                </div>
                                <InputError message={errors.cooldown_days} />
                            </Row>
                            {cooldowns.length > 0 && (
                                <div>
                                    <p className="text-sm font-medium">Packages with a waiting time of their own</p>
                                    <ul className="mt-2 divide-y rounded-md border text-sm">
                                        {cooldowns.map((item) => (
                                            <li key={item.url} className="flex flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2">
                                                <Link href={item.url} className="font-mono break-all hover:underline">
                                                    {item.name}
                                                </Link>
                                                <EcosystemBadge ecosystem={item.ecosystem} />
                                                <span className="text-muted-foreground ml-auto">{cooldownLabel(item.days)}</span>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                            <Row
                                id="dev-versions"
                                label="Development versions"
                                help="Branches of Composer packages, such as dev-main. They follow every commit, so the waiting time cannot apply to them; their archives are still scanned."
                            >
                                <label className="flex items-center gap-2 text-sm">
                                    <Checkbox
                                        id="dev-versions"
                                        checked={form.data.dev_versions}
                                        onCheckedChange={(v) => form.setData('dev_versions', v === true)}
                                    />
                                    Serve development versions
                                </label>
                            </Row>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Known problems</CardTitle>
                            <CardDescription>
                                Advisories come from Packagist and from npm and are refreshed every night.{' '}
                                {malware.fetched_at
                                    ? `Versions on the malware list of Packagist (${plural(malware.count, 'package', 'packages')}, fetched ${timeAgo(malware.fetched_at)}) are always refused.`
                                    : 'Versions on the malware list of Packagist are always refused; the list is fetched by the nightly sync.'}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-6">
                            <Row
                                id="advisories"
                                label="Security advisories"
                                help="Refuse the versions a published advisory of this severity, or a worse one, applies to. Lower ones are shown, not refused."
                            >
                                <Select
                                    value={form.data.advisories}
                                    onValueChange={(v) => form.setData('advisories', v as PackageRules['advisories'])}
                                >
                                    <SelectTrigger id="advisories">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="low">Refuse from low</SelectItem>
                                        <SelectItem value="medium">Refuse from medium</SelectItem>
                                        <SelectItem value="high">Refuse from high</SelectItem>
                                        <SelectItem value="critical">Refuse critical only</SelectItem>
                                        <SelectItem value="off">Never refuse</SelectItem>
                                    </SelectContent>
                                </Select>
                            </Row>
                            <Row
                                id="scan"
                                label="Archive scan"
                                help="Every archive is read before it is served: encoded code that gets executed, web shells, code hidden in pictures, obfuscated install scripts, links and paths that leave the package. Refuse from this severity."
                            >
                                <Select value={form.data.scan} onValueChange={(v) => form.setData('scan', v as PackageRules['scan'])}>
                                    <SelectTrigger id="scan">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="medium">Refuse from medium</SelectItem>
                                        <SelectItem value="high">Refuse from high</SelectItem>
                                        <SelectItem value="critical">Refuse critical only</SelectItem>
                                        <SelectItem value="off">Never refuse</SelectItem>
                                    </SelectContent>
                                </Select>
                            </Row>
                            <Row
                                id="install-scripts"
                                label="npm install scripts"
                                help="A package with an install script runs code on every machine that installs it. Refusing them breaks the honest packages that need one, unless they are trusted names."
                            >
                                <Select
                                    value={form.data.install_scripts}
                                    onValueChange={(v) => form.setData('install_scripts', v as PackageRules['install_scripts'])}
                                >
                                    <SelectTrigger id="install-scripts">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="allow">Serve and label them</SelectItem>
                                        <SelectItem value="block">Refuse unless trusted</SelectItem>
                                    </SelectContent>
                                </Select>
                            </Row>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Names</CardTitle>
                            <CardDescription>
                                One name per line. A star stands for anything: <span className="font-mono">spatie/*</span> is every Composer package
                                of that vendor, <span className="font-mono">@acme/*</span> every npm package of that scope.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-6 lg:grid-cols-2">
                            {lists.map(({ key, title, help, placeholder }) => (
                                <div key={key} className="grid content-start gap-2">
                                    <Label htmlFor={`names-${key}`}>{title}</Label>
                                    <p className="text-muted-foreground text-sm">{help}</p>
                                    <Textarea
                                        id={`names-${key}`}
                                        value={form.data[key]}
                                        onChange={(e) => form.setData(key, e.target.value)}
                                        rows={4}
                                        placeholder={placeholder}
                                        className="font-mono text-[13px]"
                                        spellCheck={false}
                                    />
                                    <InputError message={listError(key)} />
                                </div>
                            ))}
                        </CardContent>
                    </Card>
                </fieldset>

                {can.admin && (
                    <div className="flex items-center gap-3">
                        <Button disabled={form.processing}>Save rules</Button>
                        {form.recentlySuccessful && <span className="text-muted-foreground text-sm">Saved.</span>}
                    </div>
                )}

                {history.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">Changes</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <ul className="divide-y text-sm">
                                {history.map((change, index) => (
                                    <li key={index} className="flex flex-wrap justify-between gap-x-4 py-2 first:pt-0 last:pb-0">
                                        <span>{change.detail}</span>
                                        <span className="text-muted-foreground">
                                            {change.user ?? 'Somebody'}, {timeAgo(change.at)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </CardContent>
                    </Card>
                )}
            </form>
        </AppLayout>
    );
}
