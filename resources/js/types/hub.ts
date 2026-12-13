export interface Option {
    value: string;
    label: string;
}

export interface ProjectSummary {
    name: string;
    slug: string;
    description: string | null;
    stack: string;
    role: string;
    repositories_count: number;
    members_count: number;
    updated_at: number;
}

export interface ProjectInfo {
    name: string;
    slug: string;
    description?: string | null;
    stack?: string;
}

export interface RepositorySummary {
    name: string;
    slug: string;
    description: string | null;
    default_branch: string;
    pushed_at: number | null;
}

export interface RepositoryInfo {
    name: string;
    slug: string;
    description: string | null;
    default_branch: string;
    clone_url: string;
}

export interface Member {
    name: string;
    email: string;
    role: string;
}

export interface Commit {
    sha: string;
    short: string;
    author_name: string;
    author_email: string;
    date: number;
    subject: string;
}

export interface TreeEntry {
    name: string;
    path: string;
    type: 'tree' | 'blob' | 'commit';
    mode: string;
    sha: string;
    size: number | null;
    commit: Commit | null;
}

export interface Abilities {
    write: boolean;
    manage: boolean;
}

/** Props shared by every repository page. */
export interface RepositoryPageProps {
    project: ProjectInfo;
    repository: RepositoryInfo;
    can: Abilities;
}

export interface AccessTokenInfo {
    id: number;
    name: string;
    created_at: number;
    last_used_at: number | null;
    expires_at: number | null;
    expired: boolean;
}
