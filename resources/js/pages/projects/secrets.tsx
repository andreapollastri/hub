import { CodeBlock } from '@/components/code-block';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { timeAgo, urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type ProjectInfo, type SecretInfo } from '@/types/hub';
import { Head, router, useForm } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { type FormEventHandler } from 'react';

interface Props {
    project: ProjectInfo;
    file: string;
    secrets: SecretInfo[];
}

export default function ProjectSecrets({ project, file, secrets }: Props) {
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Projects', href: urls.projects() },
        { title: project.name, href: urls.project(project.slug) },
        { title: 'Secrets', href: urls.secrets(project.slug) },
    ];

    const form = useForm({ name: '', value: '' });
    const replacing = secrets.some((secret) => secret.name === form.data.name);

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.post(urls.secrets(project.slug), { preserveScroll: true, onSuccess: () => form.reset() });
    };

    const remove = (secret: SecretInfo) => {
        if (window.confirm(`Delete ${secret.name}? Pipelines that ask for it will stop before they start.`)) {
            router.delete(`${urls.secrets(project.slug)}/${secret.id}`, { preserveScroll: true });
        }
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Secrets · ${project.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div>
                    <h1 className="text-2xl font-semibold tracking-tight">Secrets</h1>
                    <p className="text-muted-foreground text-sm">
                        Values the pipelines of {project.name} need and the repositories must not contain: an API key, a licence, a password.
                    </p>
                </div>

                <div className="grid items-start gap-4 lg:grid-cols-3">
                    <Card className="lg:col-span-2">
                        <CardHeader>
                            <CardTitle className="text-base">Secrets of this project</CardTitle>
                            <CardDescription>
                                Stored encrypted. A value is never shown again, here or anywhere else: it can be replaced or deleted.
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            {secrets.length === 0 ? (
                                <p className="text-muted-foreground text-sm">No secrets yet.</p>
                            ) : (
                                <ul className="divide-y">
                                    {secrets.map((secret) => (
                                        <li key={secret.id} className="flex flex-wrap items-center gap-x-4 gap-y-1 py-3 first:pt-0 last:pb-0">
                                            <KeyRound className="text-muted-foreground size-4" />
                                            <div className="min-w-0 flex-1">
                                                <p className="font-mono text-sm font-medium">{secret.name}</p>
                                                <p className="text-muted-foreground text-xs">
                                                    Set {timeAgo(secret.updated_at)}
                                                    {secret.updated_by ? ` by ${secret.updated_by}` : ''}
                                                </p>
                                            </div>
                                            <Button type="button" variant="outline" size="sm" onClick={() => form.setData('name', secret.name)}>
                                                Replace
                                            </Button>
                                            <Button type="button" variant="outline" size="sm" onClick={() => remove(secret)}>
                                                Delete
                                            </Button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </CardContent>
                    </Card>

                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">{replacing ? 'Replace a secret' : 'Add a secret'}</CardTitle>
                            <CardDescription>The name is the environment variable a job gets.</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <form onSubmit={submit} className="grid gap-4">
                                <div className="grid gap-2">
                                    <Label htmlFor="secret-name">Name</Label>
                                    <Input
                                        id="secret-name"
                                        value={form.data.name}
                                        onChange={(e) => form.setData('name', e.target.value.toUpperCase())}
                                        placeholder="STRIPE_KEY"
                                        className="font-mono"
                                        autoComplete="off"
                                        required
                                    />
                                    <InputError message={form.errors.name} />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="secret-value">Value</Label>
                                    <Textarea
                                        id="secret-value"
                                        value={form.data.value}
                                        onChange={(e) => form.setData('value', e.target.value)}
                                        rows={3}
                                        className="font-mono text-[13px]"
                                        autoComplete="off"
                                        spellCheck={false}
                                        required
                                    />
                                    <InputError message={form.errors.value} />
                                </div>
                                <Button disabled={form.processing}>{replacing ? 'Replace secret' : 'Add secret'}</Button>
                            </form>
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Use a secret in a pipeline</CardTitle>
                        <CardDescription>
                            List it in <span className="font-mono">{file}</span>. The steps get it as an environment variable, and its value is
                            replaced in their logs. Whoever can push to a repository of the project can write a step that uses it: give secrets the
                            narrowest rights they can have.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <div className="bg-muted rounded-md">
                            <CodeBlock numbers={false} language="yaml" code={`secrets: [STRIPE_KEY]\n\nstages:\n  test:\n    - pest\n`} />
                        </div>
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
