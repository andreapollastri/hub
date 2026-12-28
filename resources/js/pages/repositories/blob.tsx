import { CloneDialog } from '@/components/clone-dialog';
import { CodeBlock } from '@/components/code-block';
import { CommitBar, DownloadZipButton, repositoryBreadcrumbs, RepositoryTitle, RevisionBar } from '@/components/repository';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { languageFor } from '@/lib/highlight';
import { formatBytes, plural, urls } from '@/lib/hub';
import { type Commit, type RepositoryPageProps } from '@/types/hub';
import { Head, Link } from '@inertiajs/react';
import { Pencil } from 'lucide-react';

interface Props extends RepositoryPageProps {
    branches: string[];
    revision: string;
    path: string;
    file: { size: number; content: string | null; binary: boolean; too_large: boolean };
    latest: Commit | null;
    editable: boolean;
}

export default function RepositoryBlob({ project, repository, can, branches, revision, path, file, latest, editable }: Props) {
    const name = path.split('/').pop()!;
    const lines = file.content === null ? 0 : file.content.replace(/\n$/, '').split('\n').length;

    return (
        <AppLayout breadcrumbs={repositoryBreadcrumbs(project, repository)}>
            <Head title={`${name} · ${repository.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Code">
                    <CloneDialog repository={repository} />
                    <DownloadZipButton project={project} repository={repository} revision={revision} />
                </RepositoryTitle>

                <RevisionBar project={project} repository={repository} revision={revision} branches={branches} path={path}>
                    {editable && (
                        <Button asChild>
                            <Link href={urls.edit(project.slug, repository.slug, revision, path)}>
                                <Pencil />
                                Edit
                            </Link>
                        </Button>
                    )}
                </RevisionBar>

                <Card className="overflow-hidden">
                    <CommitBar commit={latest} project={project} repository={repository} />
                    <div className="text-muted-foreground flex flex-wrap items-center gap-x-3 border-b px-4 py-2 text-xs">
                        <span className="text-foreground font-mono text-[13px] font-medium">{name}</span>
                        {file.content !== null && <span>{plural(lines, 'line', 'lines')}</span>}
                        <span>{formatBytes(file.size)}</span>
                    </div>
                    {file.content !== null ? (
                        <CodeBlock linked code={file.content} language={languageFor(path)} />
                    ) : (
                        <p className="text-muted-foreground p-6 text-sm">
                            {file.too_large
                                ? 'This file is too large to show here. Download the ZIP or clone the repository to read it.'
                                : 'This is a binary file. Download the ZIP or clone the repository to open it.'}
                        </p>
                    )}
                </Card>
            </div>
        </AppLayout>
    );
}
