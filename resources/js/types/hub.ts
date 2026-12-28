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
    /** Null when this Hub does not answer over SSH. */
    ssh_url: string | null;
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

export interface TokenAccessOption extends Option {
    purpose: string;
    description: string;
}

export interface AccessTokenInfo {
    id: number;
    name: string;
    /** What it opens: "Read only", "Git" or "Git and API". */
    access: string;
    created_at: number;
    last_used_at: number | null;
    expires_at: number | null;
    expired: boolean;
}

export interface SshKeyInfo {
    id: number;
    name: string;
    type: string;
    fingerprint: string;
    created_at: number;
    last_used_at: number | null;
}

/** One line of the security log. */
export interface AuditEventInfo {
    id: number;
    at: number;
    action: string;
    /** Worth a second look: a failed sign-in, a push that took commits away. */
    warning: boolean;
    actor: string | null;
    project: { name: string; slug: string } | null;
    repository: string | null;
    subject: string | null;
    door: string;
    ip: string | null;
    agent: string | null;
}

export type PipelineStatus = 'queued' | 'pending' | 'running' | 'passed' | 'failed' | 'canceled' | 'skipped';

export interface PipelineRunSummary {
    number: number;
    status: PipelineStatus;
    canceling: boolean;
    trigger: string;
    ref: string;
    ref_type: 'branch' | 'tag';
    commit: { sha: string; short: string; subject: string | null; author: string | null };
    by: string | null;
    created_at: number;
    duration: number | null;
    /** The .hub.yml could not be read: the run failed before it started. */
    invalid: boolean;
}

export interface PipelineStep {
    id: number;
    name: string;
    command: string;
    /** The first step of every job, where Hub gets the container ready. */
    setup: boolean;
    status: PipelineStatus;
    exit_code: number | null;
    duration: number | null;
}

export interface PipelineJob {
    id: number;
    stage: string;
    php: string;
    status: PipelineStatus;
    duration: number | null;
    steps: PipelineStep[];
}

export interface PipelineRunDetail extends PipelineRunSummary {
    error: string | null;
    services: string[];
    secrets: string[];
    /** Environments of the deploy section: read, and not deployed yet. */
    deploy: string[];
    /** Queued for a while: the runner may not be running. */
    stalled: boolean;
    jobs: PipelineJob[];
}

export interface WebhookInfo {
    id: number;
    url: string;
    /** The only branch it hears of, or null for every branch and tag. */
    branch: string | null;
    created_at: number;
    created_by: string | null;
    last_delivered_at: number | null;
    last_status: number | null;
    last_error: string | null;
}

export interface SecretInfo {
    id: number;
    name: string;
    updated_at: number;
    updated_by: string | null;
}
