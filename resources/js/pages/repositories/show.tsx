import { CloneDialog } from '@/components/clone-dialog';
import { CodeBlock } from '@/components/code-block';
import { CommitBar, DownloadZipButton, repositoryBreadcrumbs, RepositoryTitle, RevisionBar } from '@/components/repository';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { timeAgo, urls } from '@/lib/hub';
import { type SharedData } from '@/types';
import { type Commit, type RepositoryPageProps, type TreeEntry } from '@/types/hub';
import { Head, Link, usePage } from '@inertiajs/react';
import { File, Folder, FolderGit2, History } from 'lucide-react';

interface Props extends RepositoryPageProps {
    empty: boolean;
    branches: string[];
    revision: string;
    path: string;
    entries: TreeEntry[];
    latest: Commit | null;
}

export default function RepositoryShow({ project, repository, can, empty, branches, revision, path, entries, latest }: Props) {
    // The way this person signs in from Git: the same choice the Clone dialog makes.
    const { has_ssh_keys } = usePage<SharedData>().props;
    const address = has_ssh_keys && repository.ssh_url ? repository.ssh_url : repository.clone_url;
    const parent = path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '';

    return (
        <AppLayout breadcrumbs={repositoryBreadcrumbs(project, repository)}>
            <Head title={`${repository.name} · ${project.name}`} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <RepositoryTitle project={project} repository={repository} can={can} tab="Code">
                    <CloneDialog repository={repository} />
                    {!empty && <DownloadZipButton project={project} repository={repository} revision={revision} />}
                </RepositoryTitle>

                {empty ? (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">This repository is empty</CardTitle>
                            <CardDescription>
                                Push your first commit. If Git has never signed in to this Hub from your computer, start from the Clone button: it
                                shows how.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-4">
                            <div className="grid gap-2">
                                <p className="text-sm font-medium">Start a new repository</p>
                                <div className="bg-muted rounded-md">
                                    <CodeBlock
                                        numbers={false}
                                        language="bash"
                                        code={`git clone ${address}\ncd ${repository.slug}\necho "# ${repository.name}" > README.md\ngit add README.md\ngit commit -m "Initial commit"\ngit push -u origin ${repository.default_branch}`}
                                    />
                                </div>
                            </div>
                            <div className="grid gap-2">
                                <p className="text-sm font-medium">Or push an existing one</p>
                                <div className="bg-muted rounded-md">
                                    <CodeBlock
                                        numbers={false}
                                        language="bash"
                                        code={`git remote add origin ${address}\ngit push -u origin ${repository.default_branch}`}
                                    />
                                </div>
                            </div>
                        </CardContent>
                    </Card>
                ) : (
                    <>
                        <RevisionBar project={project} repository={repository} revision={revision} branches={branches} path={path}>
                            <Button variant="outline" size="sm" asChild>
                                <Link href={urls.commits(project.slug, repository.slug, revision)}>
                                    <History />
                                    History
                                </Link>
                            </Button>
                        </RevisionBar>
                        <Card className="overflow-hidden">
                            <CommitBar commit={latest} project={project} repository={repository} />
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Name</TableHead>
                                        <TableHead>Last commit</TableHead>
                                        <TableHead className="text-right">Updated</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {path !== '' && (
                                        <TableRow>
                                            <TableCell colSpan={3}>
                                                <Link
                                                    href={urls.tree(project.slug, repository.slug, revision, parent)}
                                                    className="flex items-center gap-2 font-mono text-[13px] hover:underline"
                                                    aria-label="Parent directory"
                                                >
                                                    <Folder className="text-muted-foreground size-4" />
                                                    ..
                                                </Link>
                                            </TableCell>
                                        </TableRow>
                                    )}
                                    {entries.map((entry) => {
                                        const Icon = entry.type === 'tree' ? Folder : entry.type === 'commit' ? FolderGit2 : File;
                                        const href =
                                            entry.type === 'tree'
                                                ? urls.tree(project.slug, repository.slug, revision, entry.path)
                                                : urls.blob(project.slug, repository.slug, revision, entry.path);

                                        return (
                                            <TableRow key={entry.path}>
                                                <TableCell>
                                                    {entry.type === 'commit' ? (
                                                        <span className="flex items-center gap-2 font-mono text-[13px]">
                                                            <Icon className="text-muted-foreground size-4" />
                                                            {entry.name}
                                                        </span>
                                                    ) : (
                                                        <Link href={href} className="flex items-center gap-2 font-mono text-[13px] hover:underline">
                                                            <Icon className="text-muted-foreground size-4" />
                                                            {entry.name}
                                                        </Link>
                                                    )}
                                                </TableCell>
                                                <TableCell className="text-muted-foreground max-w-0 truncate">{entry.commit?.subject}</TableCell>
                                                <TableCell className="text-muted-foreground text-right whitespace-nowrap">
                                                    {entry.commit ? timeAgo(entry.commit.date) : ''}
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </Card>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
