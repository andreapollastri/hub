export interface Option {
    value: string;
    label: string;
}

/** A provider of single sign-on, for its button. */
export interface SignInProvider {
    slug: string;
    name: string;
}

/** What ties an account to a provider. */
export interface SignOnIdentity extends SignInProvider {
    id: number;
    email: string | null;
    last_login_at: number | null;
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
    me: boolean;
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
    /** A member. An administrator who is not one looks after the project and does not read it. */
    read: boolean;
    write: boolean;
    manage: boolean;
    /** An owner of the project, or an administrator of the server. */
    own: boolean;
}

export interface Membership {
    slug: string;
    name: string;
    role: string;
}

export interface PersonSummary {
    id: number;
    name: string;
    email: string;
    admin: boolean;
    suspended_at: number | null;
    last_active_at: number | null;
    /** False for an account that a provider made, until they choose one. */
    password: boolean;
    /** The slugs of the providers they came in with. */
    sign_on: string[];
    two_factor: boolean;
    passkeys: boolean;
}

/** Props shared by every repository page. */
export interface RepositoryPageProps {
    project: ProjectInfo;
    repository: RepositoryInfo;
    can: Abilities;
    /** Pull requests waiting. */
    open_pulls?: number;
}

export interface BranchRule {
    id: number;
    pattern: string;
    push: string;
    merge: string;
    force: boolean;
    delete: boolean;
    approvals: number;
    pipeline: boolean;
    security: boolean;
}

/** A line of a diff: "+", "-" or " ", its number before and after, and its text. */
export type DiffLine = [string, number | null, number | null, string];

export type DiffSide = 'old' | 'new';

export interface DiffFile {
    path: string;
    old_path: string | null;
    status: 'added' | 'deleted' | 'renamed' | 'changed';
    mode: string | null;
    additions: number;
    deletions: number;
    binary: boolean;
    large: boolean;
    hunks: { old: number; new: number; title: string; lines: DiffLine[] }[];
}

export interface Diff {
    files: DiffFile[];
    files_count: number;
    additions: number;
    deletions: number;
    cut: boolean;
}

/** The last pipeline of a commit. */
export interface PipelineSummary {
    number: number;
    status: PipelineStatus;
    duration: number | null;
    commit: string;
    /** What its tests and checks said about the code, on the page of a pull request. */
    notes?: number;
}

export type PullStatus = 'open' | 'merged' | 'closed';

export interface PullSummary {
    number: number;
    title: string;
    source: string;
    target: string;
    status: PullStatus;
    draft: boolean;
    author: string | null;
    created_at: number;
    updated_at: number;
    finished_at: number | null;
}

export interface PullInfo extends PullSummary {
    commits: number;
    files_count: number;
    additions: number;
    deletions: number;
    description: string | null;
    description_html: string;
    head_sha: string;
    merge_sha: string | null;
    finished_by: string | null;
    mine: boolean;
    comments_count: number;
}

export interface PullMerge {
    open: boolean;
    can_delete_branch?: boolean;
    ready: boolean;
    waiting: string[];
    conflicts: string[];
    refusal: string | null;
    approvals: number;
    approvals_needed: number;
    pipeline_needed: boolean;
    security_needed: boolean;
    /** What it brings that the target has not. Null while the scan is not over. */
    findings: Omit<FindingInfo, 'repository' | 'branch' | 'can_decide'>[] | null;
}

export type Verdict = 'approved' | 'changes' | 'comment';

export interface PullReviewer {
    id: number;
    name: string;
    asked: boolean;
    verdict: Verdict | null;
    stale: boolean;
}

export interface PullComment {
    id: number;
    by: string | null;
    at: number;
    edited: boolean;
    body: string;
    body_html: string;
    mine: boolean;
    can_delete: boolean;
}

export interface PullThread {
    id: number;
    at: number;
    path: string | null;
    side: DiffSide | null;
    /** Where the line is now, or null when it changed. */
    line: number | null;
    was: number | null;
    excerpt: DiffLine[] | null;
    resolved: boolean;
    resolved_by: string | null;
    can_resolve: boolean;
    comments: PullComment[];
}

export type PullTimelineItem =
    | { kind: 'event'; id: string; at: number; by: string | null; type: string; details: Record<string, unknown> }
    | { kind: 'review'; id: string; at: number; by: string | null; verdict: Verdict; body_html: string; commit: string; stale: boolean }
    | { kind: 'thread'; id: string; at: number; thread: PullThread };

export interface TokenAccessOption extends Option {
    purpose: string;
    description: string;
}

export interface AccessTokenInfo {
    id: number;
    name: string;
    /** What it opens: "Packages only", "Read only", "Git" or "Git and API". */
    access: string;
    /** The only project, and the only packages, when it does not open them all. */
    project: string | null;
    packages: string[] | null;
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
    /** "project/repository" as it was called then: all that is left of what was deleted. */
    about: string | null;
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

/** What a step said about the code: a remark of a check, or a test that failed. */
export interface CodeNote {
    id: number;
    kind: 'test' | 'check';
    level: 'error' | 'warning' | 'notice';
    title: string | null;
    message: string;
    path: string | null;
    line: number | null;
    /** The name of the step that said it. */
    step: string;
}

export interface TestResults {
    total: number;
    failed: number;
    skipped: number;
    seconds: number;
}

export interface PipelineArtifact {
    id: number;
    name: string;
    php: string | null;
    file: string;
    size: number;
    expires_at: number;
}

export interface PipelineSchedule {
    cron: string;
    timezone: string;
    branch: string | null;
    next_at: number;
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
    tests: TestResults | null;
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
    /** What went wrong without failing the run. */
    warnings: string[];
    tests: TestResults | null;
    notes: CodeNote[];
    artifacts: PipelineArtifact[];
    services: string[];
    secrets: string[];
    /** What was sent somewhere of the same commit. */
    deployments: DeploymentSummary[];
    /** Queued for a while: the runner may not be running. */
    stalled: boolean;
    jobs: PipelineJob[];
}

export interface SecretInfo {
    id: number;
    name: string;
    updated_at: number;
    updated_by: string | null;
}

export interface DeployTokenInfo {
    id: number;
    name: string;
    /** Whether it installs packages too. */
    packages: boolean;
    created_at: number;
    created_by: string | null;
    last_used_at: number | null;
}

export type WebhookEvent = 'push' | 'pipeline' | 'pull_request' | 'deployment';

/** The copy of a repository on GitHub. */
export interface MirrorInfo {
    url: string;
    place: string;
    html_url: string;
    /** Names with * for anything, or null for every branch. */
    branches: string[] | null;
    tags: boolean;
    state: 'new' | 'working' | 'fine' | 'stuck' | 'failed';
    error: string | null;
    stuck: { name: string; tag: boolean; why: 'diverged' | 'refused'; said: string | null }[];
    synced_at: number | null;
    tried_at: number | null;
    retry_at: number | null;
    created_by: string | null;
    created_at: number | null;
}

export interface WebhookInfo {
    id: number;
    url: string;
    /** The only branch it hears of, or null for every branch and tag. */
    branch: string | null;
    events: WebhookEvent[];
    created_at: number;
    created_by: string | null;
    delivered_at: number | null;
    /** How the last call went: null when there was none. */
    delivered: boolean | null;
    status: number | null;
    error: string | null;
}

export type Ecosystem = 'composer' | 'npm';

export type Severity = 'low' | 'medium' | 'high' | 'critical';

/** A problem of security in the code of a repository. */
export interface FindingInfo {
    fingerprint: string;
    kind: 'secret' | 'dependency' | 'code';
    rule: string;
    severity: Severity;
    title: string;
    path: string;
    line: number | null;
    excerpt: string | null;
    details: { package: string; version: string; fixed: string | null; link: string | null; cve: string | null; dev: boolean } | null;
    state: 'open' | 'dismissed' | 'fixed';
    reason: string | null;
    reason_label: string | null;
    note: string | null;
    decided_by: string | null;
    decided_at: number | null;
    seen_at: number | null;
    gone_at: number | null;
    fixed_at: number | null;
    /** "project/repository" */
    repository: string;
    branch: string;
    can_decide: boolean;
}

export interface FindingFilters {
    state: FindingInfo['state'];
    kind: string | null;
}

export interface FindingsPage {
    findings: FindingInfo[];
    previous: string | null;
    next: string | null;
    severities: Record<Severity, number>;
    kinds: { value: string; label: string; count: number }[];
    filters: FindingFilters;
}

export type VerdictStatus = 'allowed' | 'held' | 'blocked';

export interface PackageSummary {
    id: number;
    ecosystem: Ecosystem;
    name: string;
    kind: 'private' | 'mirror';
    status: 'active' | 'requested' | 'blocked';
    description: string | null;
    latest: string | null;
    versions_count: number;
    stored_count: number;
    flagged_count: number;
    advisories_count: number;
    installs: number;
    source: { project: string; project_slug: string; repository: string | null; repository_slug: string | null } | null;
    requested_by: string | null;
    /** On the direct list: clients get it from the public registry, not from here. */
    direct: boolean;
    synced_at: number | null;
    created_at: number | null;
    error: string | null;
    url: string;
}

export interface PackageDetail extends PackageSummary {
    checked_at: number | null;
    changed_at: number | null;
    upstream: string | null;
    install: string;
    /** New versions wait for a pipeline that passes, or for npm come from one. */
    gated: boolean;
    shared_with: { id: number; name: string }[];
    /** Days a new release waits: the number of this package, if it has one, and the one it has otherwise. Null for a private package. */
    cooldown: { own: number | null; usual: number; trusted: boolean } | null;
}

export interface PackageFinding {
    rule: string;
    severity: Severity;
    title: string;
    file: string | null;
    line: number | null;
    excerpt: string | null;
}

export interface PackageVersionRow {
    version: string;
    released_at: number | null;
    dev: boolean;
    scripts: boolean;
    verdict: { status: VerdictStatus; code: string; reason: string };
    stored: boolean;
    size: number | null;
    reference: string | null;
    scanned_at: number | null;
    risk: Severity | null;
    downloads: number;
    decision: 'approved' | 'blocked' | null;
    decided_by: string | null;
    note: string | null;
    findings: PackageFinding[];
    advisories: { key: string; cve: string | null; severity: Severity }[];
}

export interface PackageAdvisory {
    key: string;
    title: string;
    link: string | null;
    cve: string | null;
    severity: Severity;
    affected: string;
}

export interface PackageEventRow {
    action: string;
    version: string | null;
    detail: string | null;
    user: string | null;
    at: number | null;
}

export interface PackageRules {
    composer_mirror: boolean;
    npm_mirror: boolean;
    new_packages: 'allow' | 'review';
    cooldown_days: number;
    advisories: 'off' | Severity;
    scan: 'off' | 'medium' | 'high' | 'critical';
    dev_versions: boolean;
    install_scripts: 'allow' | 'block';
    trusted: string[];
    denied: string[];
    allowed: string[];
    reserved: string[];
    direct: string[];
}

/** A mirrored package with a waiting time of its own. */
export interface PackageCooldown {
    ecosystem: Ecosystem;
    name: string;
    days: number;
    url: string;
}

export interface RegistryInfo {
    composer: string;
    npm: string;
    host: string;
    tokens: string;
}

/** A build of Hub: a release tag, or the commit of a branch. */
export interface Build {
    name: string;
    url: string | null;
}

export interface UpdatesInfo {
    managed: boolean;
    channel: 'stable' | 'beta';
    automatic: boolean;
    nightly: string;
    version: string | null;
    installed: Build | null;
    newest: Build | null;
    available: string | null;
    /** The changelog, in the repository Hub is installed from. */
    changelog: string | null;
    waiting: string | null;
    checked_at: number | null;
    running: boolean;
    message: string | null;
    last: { status: 'ok' | 'up-to-date' | 'failed'; message: string | null; finished_at: number | null; automatic: boolean; log: string[] } | null;
}

/** Where backups are sent. What signs Hub in there never comes to the browser. */
export interface BackupDestinationInfo {
    id: number;
    name: string;
    driver: 's3' | 'sftp';
    place: string;
    config: Record<string, string | number | null>;
    enabled: boolean;
    last_ok_at: number | null;
    tested_at: number | null;
    failing_since: number | null;
    late: boolean;
}

export interface BackupRunInfo {
    id: number;
    kind: 'backup' | 'test' | 'restore';
    status: 'queued' | 'running' | 'ok' | 'warning' | 'failed';
    destination: string | null;
    destination_id: number;
    snapshot: string | null;
    message: string | null;
    done: number;
    total: number;
    size: number;
    uploaded: number;
    user: string | null;
    at: number | null;
    seconds: number | null;
}

export interface BackupSnapshot {
    name: string;
    size: number;
    problems: string[];
    packages: number;
    archive: string;
    repositories: BackedUpRepository[];
}

export interface BackedUpRepository {
    key: string;
    name: string;
    project_id: number | null;
    branches: number;
    size: number;
    path: string;
    saved_at: string;
    here: string | null;
}

export type DeploymentStatus =
    | 'checking'
    | 'waiting'
    | 'queued'
    | 'running'
    | 'succeeded'
    | 'failed'
    | 'rolled_back'
    | 'blocked'
    | 'rejected'
    | 'canceled'
    | 'superseded';

export interface DeploymentSummary {
    number: number;
    kind: 'deploy' | 'rollback';
    status: DeploymentStatus;
    label: string;
    environment: string;
    /** The pull request it is a preview of. */
    pull: { number: number; title: string } | null;
    commit: { sha: string; short: string; subject: string };
    ref: string | null;
    by: string | null;
    /** It went because of a push, and nobody asked. */
    automatic: boolean;
    decided_by: string | null;
    decided_at: number | null;
    note: string | null;
    pipeline: number | null;
    /** As the server calls it. */
    release: string | null;
    site: string | null;
    error: string | null;
    created_at: number;
    finished_at: number | null;
    duration: number | null;
    over: boolean;
}

export interface DeploymentStep {
    key: string;
    label: string;
    state: 'running' | 'done' | 'failed' | 'skipped';
    text: string | null;
    at: number;
    until: number | null;
    log: string | null;
}

export interface DeploymentDetail extends DeploymentSummary {
    steps: DeploymentStep[];
    server: string;
    app: string | null;
    cancelable: boolean;
    paused: boolean;
}

export interface EnvironmentInfo {
    name: string;
    comes_from: string;
    default_branch: string;
    server: string;
    app: string;
    domain: string | null;
    php: string | null;
    error: string | null;
    /** The server is there, and the application is not. */
    missing: boolean;
    creating: boolean;
    checked_at: number | null;
    /** One application for each pull request. */
    pulls: boolean;
    approval: boolean;
    always_ask: boolean;
    file_asks: boolean;
    health: string | null;
    smoke: string | null;
    rollback: boolean;
    env: string[];
    paused: { at: number; by: string | null; why: string | null } | null;
    gone: boolean;
    live: {
        release: string;
        at: number | null;
        number: number | null;
        by: string | null;
        commit: { sha: string; short: string; subject: string } | null;
        behind: number | null;
    } | null;
    latest: DeploymentSummary | null;
    back_to: { release: string; short: string; subject: string } | null;
    previews: {
        number: number;
        title: string;
        url: string | null;
        app: string;
        short: string | null;
        at: number | null;
        closing: boolean;
        error: string | null;
    }[];
}

export interface ServerInfo {
    id: number;
    name: string;
    url: string;
    version: string | null;
    error: string | null;
    tells: boolean;
    checked_at: number | null;
    heard_at: number | null;
    all_projects: boolean;
    projects: { id: number; name: string }[];
    environments: {
        repository: string;
        name: string;
        app: string;
        domain: string | null;
        php: string | null;
        error: string | null;
        /** How many there are now. Null for an environment that is not for the pull requests. */
        previews: number | null;
        live_at: number | null;
    }[];
}

/** The application of a pull request. */
export interface PreviewInfo {
    url: string | null;
    commit: string | null;
    /** What is live there is the last commit of the pull request. */
    current: boolean;
    latest: DeploymentSummary | null;
}
