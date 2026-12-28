import { DiffView } from '@/components/diff';
import InputError from '@/components/input-error';
import { CommitList, repositoryBreadcrumbs, RepositoryTitle } from '@/components/repository';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { urls } from '@/lib/hub';
import { type Commit, type Diff, type RepositoryPageProps } from '@/types/hub';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { type FormEventHandler } from 'react';

interface Compared {
    related: boolean;
    existing: number | null;
    commits: Commit[];
    diff: Diff | null;
    title: string;
}

interface Props extends RepositoryPageProps {
    branches: string[];
    source: string | null;
    target: string | null;
    compared: Compared | null;
    people: { id: number; name: string }[];
}

export default function NewPullRequest({ project, repository, can, branches, source, target, compared, people }: Props) {
    const base = urls.pulls(project.slug, repository.slug);
    const compare = (branches: { source: string | null; target: string | null }) =>
        router.get(`${base}/new`, Object.fromEntries(Object.entries(branches).filter(([, branch]) => branch)) as Record<string, string>);

    const pick = (label: string, value: string | null, onChange: (branch: string) => void) => (
        <div className="grid min-w-0 flex-1 gap-2">
            <Label>{label}</Label>
            <Select value={value ?? ''} onValueChange={onChange}>
                <SelectTrigger aria-label={label} className="font-mono">
                    <SelectValue placeholder="Choose a branch" />
                </SelectTrigger>
                <SelectContent>
                    {branches.map((branch) => (
                        <SelectItem key={branch} value={branch} className="font-mono">
                            {branch}
                        </SelectItem>
                    ))}
                </SelectContent>
            </Select>
        </div>
    );

    const problem =
        source === null
            ? 'Choose the branch with your commits.'
            : source === target
              ? 'Choose two different branches.'
              : compared && !compared.related
                ? 'These two branches have no history in common.'
                : compared && compared.commits.length === 0
                  ? `${source} has nothing that is not in ${target} already.`
                  : null;

    return (
        <AppLayout
            breadcrumbs={[
                ...repositoryBreadcrumbs(project, repository),
                { title: 'Pull requests', href: base },
                { title: 'New', href: `${base}/new` },
            ]}
        >
            <Head title={`New pull request · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Pull requests" />

                <div className="flex max-w-3xl flex-wrap items-end gap-3">
                    {pick('Bring into', target, (branch) => compare({ source, target: branch }))}
                    <ArrowLeft className="text-muted-foreground mb-3 size-4 shrink-0" aria-hidden="true" />
                    {pick('The commits of', source, (branch) => compare({ source: branch, target }))}
                </div>

                {problem !== null ? (
                    <p className="text-muted-foreground text-sm">{problem}</p>
                ) : compared?.existing ? (
                    <p className="text-sm">
                        There is a pull request for this already:{' '}
                        <Link href={`${base}/${compared.existing}`} className="font-medium underline underline-offset-4">
                            #{compared.existing}
                        </Link>
                        . A push to {source} adds to it.
                    </p>
                ) : (
                    compared && (
                        <ProposeForm
                            key={`${source}→${target}`}
                            base={base}
                            source={source!}
                            target={target!}
                            title={compared.title}
                            people={people}
                        />
                    )
                )}

                {compared?.diff && compared.commits.length > 0 && (
                    <>
                        <Card>
                            <CardHeader>
                                <CardTitle className="text-base">Commits</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <CommitList commits={compared.commits} project={project} repository={repository} />
                            </CardContent>
                        </Card>
                        <DiffView diff={compared.diff} only={null} baseUrl={`${base}/new`} />
                    </>
                )}
            </div>
        </AppLayout>
    );
}

function ProposeForm({
    base,
    source,
    target,
    title,
    people,
}: {
    base: string;
    source: string;
    target: string;
    title: string;
    people: Props['people'];
}) {
    const form = useForm<{ title: string; description: string; source: string; target: string; draft: boolean; reviewers: number[] }>({
        title,
        description: '',
        source,
        target,
        draft: false,
        reviewers: [],
    });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(base);
    };

    return (
        <Card className="max-w-3xl">
            <CardContent className="pt-6">
                <form onSubmit={submit} className="grid gap-4">
                    <div className="grid gap-2">
                        <Label htmlFor="title">Title</Label>
                        <Input id="title" value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} maxLength={200} required />
                        <InputError message={form.errors.title ?? form.errors.source ?? form.errors.target} />
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="description">Description</Label>
                        <Textarea
                            id="description"
                            rows={5}
                            value={form.data.description}
                            onChange={(e) => form.setData('description', e.target.value)}
                            placeholder="What changes, and why. Markdown works."
                        />
                        <InputError message={form.errors.description} />
                    </div>
                    {people.length > 0 && (
                        <fieldset className="grid gap-2">
                            <legend className="mb-2 text-sm font-medium">Who should look at it</legend>
                            <div className="flex flex-wrap gap-x-5 gap-y-2">
                                {people.map((person) => (
                                    <Label key={person.id} className="flex items-center gap-2 font-normal">
                                        <Checkbox
                                            checked={form.data.reviewers.includes(person.id)}
                                            onCheckedChange={(checked) =>
                                                form.setData(
                                                    'reviewers',
                                                    checked
                                                        ? [...form.data.reviewers, person.id]
                                                        : form.data.reviewers.filter((id) => id !== person.id),
                                                )
                                            }
                                        />
                                        {person.name}
                                    </Label>
                                ))}
                            </div>
                        </fieldset>
                    )}
                    <Label className="flex items-center gap-2 font-normal">
                        <Checkbox checked={form.data.draft} onCheckedChange={(checked) => form.setData('draft', checked === true)} />
                        It is a draft: it cannot be merged yet
                    </Label>
                    <div>
                        <Button disabled={form.processing}>Open the pull request</Button>
                    </div>
                </form>
            </CardContent>
        </Card>
    );
}
