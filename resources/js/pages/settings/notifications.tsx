import HeadingSmall from '@/components/heading-small';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { MailWarning } from 'lucide-react';
import { type FormEventHandler } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Notifications', href: '/settings/notifications' }];

interface Props {
    topics: { value: string; label: string; description: string; on: boolean }[];
    projects: { id: number; name: string; on: boolean }[];
    email: string;
    mail_works: boolean;
}

export default function Notifications({ topics, projects, email, mail_works }: Props) {
    const form = useForm({
        topics: topics.filter((topic) => topic.on).map((topic) => topic.value),
        projects: projects.filter((project) => project.on).map((project) => project.id),
    });

    const submit: FormEventHandler = (event) => {
        event.preventDefault();
        form.put('/settings/notifications', { preserveScroll: true });
    };

    const flip = <T,>(list: T[], value: T, on: boolean) => (on ? [...list, value] : list.filter((other) => other !== value));

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Notifications" />

            <SettingsLayout>
                <form onSubmit={submit} className="space-y-8">
                    <div className="space-y-6">
                        <HeadingSmall title="Notifications" description={`What Hub writes to ${email} about. Never about what you did yourself.`} />

                        {!mail_works && (
                            <Alert>
                                <MailWarning />
                                <AlertTitle>This Hub does not send email yet</AlertTitle>
                                <AlertDescription>
                                    An administrator sets a mail server in the settings of the server. What you choose here counts from then on.
                                </AlertDescription>
                            </Alert>
                        )}

                        <ul className="divide-y rounded-md border">
                            {topics.map((topic) => (
                                <li key={topic.value}>
                                    <label className="flex cursor-pointer items-start gap-3 p-4">
                                        <Checkbox
                                            checked={form.data.topics.includes(topic.value)}
                                            onCheckedChange={(on) => form.setData('topics', flip(form.data.topics, topic.value, on === true))}
                                            className="mt-0.5"
                                        />
                                        <span className="grid gap-0.5 text-sm">
                                            <span className="font-medium">{topic.label}</span>
                                            <span className="text-muted-foreground">{topic.description}</span>
                                        </span>
                                    </label>
                                </li>
                            ))}
                        </ul>
                    </div>

                    {projects.length > 0 && (
                        <fieldset>
                            <legend className="mb-4">
                                <HeadingSmall title="From these projects" description="One without its mark stays quiet, whatever you chose above." />
                            </legend>
                            <div className="grid gap-3 sm:grid-cols-2">
                                {projects.map((project) => (
                                    <label key={project.id} className="flex cursor-pointer items-center gap-3 text-sm">
                                        <Checkbox
                                            checked={form.data.projects.includes(project.id)}
                                            onCheckedChange={(on) => form.setData('projects', flip(form.data.projects, project.id, on === true))}
                                        />
                                        {project.name}
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                    )}

                    <div className="flex items-center gap-4">
                        <Button disabled={form.processing}>Save</Button>
                        {form.recentlySuccessful && <p className="text-muted-foreground text-sm">Saved</p>}
                    </div>
                </form>
            </SettingsLayout>
        </AppLayout>
    );
}
