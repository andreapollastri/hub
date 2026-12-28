import { SectionTabs } from '@/components/section-tabs';
import { Badge } from '@/components/ui/badge';
import { urls } from '@/lib/hub';
import { type BreadcrumbItem } from '@/types';
import { type Abilities, type ProjectInfo } from '@/types/hub';
import { type ReactNode } from 'react';

/** Top-bar breadcrumbs for the pages of a project. */
export function projectBreadcrumbs(project: ProjectInfo, page?: BreadcrumbItem): BreadcrumbItem[] {
    return [{ title: 'Projects', href: urls.projects() }, { title: project.name, href: urls.project(project.slug) }, ...(page ? [page] : [])];
}

/** The name of a project with the pages this person can open. */
export function ProjectTitle({ project, can, tab, children }: { project: ProjectInfo; can: Abilities; tab: string; children?: ReactNode }) {
    return (
        <>
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div className="min-w-0">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-2xl font-semibold tracking-tight">{project.name}</h1>
                        {project.stack && <Badge variant="outline">{project.stack}</Badge>}
                    </div>
                    {project.description && <p className="text-muted-foreground text-sm">{project.description}</p>}
                </div>
                {children && <div className="flex flex-wrap items-center gap-2">{children}</div>}
            </div>
            <SectionTabs
                label={`Pages of ${project.name}`}
                current={tab}
                tabs={[
                    ...(can.read ? [{ title: 'Repositories', url: urls.project(project.slug) }] : []),
                    ...(can.own ? [{ title: 'Members', url: urls.members(project.slug) }] : []),
                    ...(can.manage ? [{ title: 'Secrets', url: urls.secrets(project.slug) }] : []),
                    ...(can.own && can.read ? [{ title: 'Security log', url: urls.audit(project.slug) }] : []),
                    ...(can.own ? [{ title: 'Settings', url: urls.projectSettings(project.slug) }] : []),
                ]}
            />
        </>
    );
}

/** Why an administrator sees a project they are not in, and what they do not see. */
export function NotAMember({ can }: { can: Abilities }) {
    return can.read ? null : (
        <p className="text-muted-foreground max-w-3xl text-sm">
            You look after this project as an administrator of the server. You are not a member of it, so its code is closed to you: add yourself if
            you need it, and the project will see that you did.
        </p>
    );
}
