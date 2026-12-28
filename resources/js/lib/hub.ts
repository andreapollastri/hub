/** Encode each segment of a path or branch name, keeping the slashes. */
export const encodePath = (path: string): string => path.split('/').map(encodeURIComponent).join('/');

const repo = (project: string, repository: string) => `/projects/${project}/${repository}`;
const at = (ref: string, path = '') => encodePath(ref) + (path ? '/' + encodePath(path) : '');

export const urls = {
    projects: () => '/projects',
    project: (project: string) => `/projects/${project}`,
    repositories: (project: string) => `/projects/${project}/repositories`,
    repository: repo,
    tree: (project: string, repository: string, ref: string, path = '') => `${repo(project, repository)}/tree/${at(ref, path)}`,
    blob: (project: string, repository: string, ref: string, path: string) => `${repo(project, repository)}/blob/${at(ref, path)}`,
    edit: (project: string, repository: string, ref: string, path: string) => `${repo(project, repository)}/edit/${at(ref, path)}`,
    archive: (project: string, repository: string, ref: string) => `${repo(project, repository)}/archive/${encodePath(ref)}.zip`,
    pipelines: (project: string, repository: string) => `${repo(project, repository)}/pipelines`,
    pipeline: (project: string, repository: string, run: number) => `${repo(project, repository)}/pipelines/${run}`,
    pipelineLog: (project: string, repository: string, run: number, step: number) => `${repo(project, repository)}/pipelines/${run}/steps/${step}`,
    pipelineArtifact: (project: string, repository: string, run: number, artifact: number) =>
        `${repo(project, repository)}/pipelines/${run}/artifacts/${artifact}`,
    deployments: (project: string, repository: string) => `${repo(project, repository)}/deployments`,
    commits: (project: string, repository: string, ref: string) => `${repo(project, repository)}/commits/${encodePath(ref)}`,
    commit: (project: string, repository: string, sha: string) => `${repo(project, repository)}/commit/${sha}`,
    pulls: (project: string, repository: string) => `${repo(project, repository)}/pulls`,
    repositorySecurity: (project: string, repository: string) => `${repo(project, repository)}/security`,
    integrations: (project: string, repository: string) => `${repo(project, repository)}/integrations`,
    secrets: (project: string) => `/projects/${project}/secrets`,
    members: (project: string) => `/projects/${project}/-/members`,
    projectSettings: (project: string) => `/projects/${project}/-/settings`,
    repositorySettings: (project: string, repository: string) => `${repo(project, repository)}/settings`,
    audit: (project: string) => `/projects/${project}/-/audit`,
    packages: (tab?: string) => (tab ? `/packages?tab=${tab}` : '/packages'),
    packageRules: () => '/packages/rules',
    tokens: () => '/settings/tokens',
    sshKeys: () => '/settings/ssh-keys',
    security: () => '/settings/security',
    twoFactor: () => '/settings/two-factor',
    activity: () => '/settings/activity',
    people: () => '/people',
    person: (id: number) => `/people/${id}`,
    servers: () => '/servers',
    singleSignOn: () => '/single-sign-on',
    updates: () => '/updates',
    backups: () => '/backups',
    backupDestination: (id: number) => `/backups/destinations/${id}`,
    docs: (page: string) => `https://hub.web.ap.it/docs/${page}/`,
};

const units: [Intl.RelativeTimeFormatUnit, number][] = [
    ['year', 31536000],
    ['month', 2592000],
    ['week', 604800],
    ['day', 86400],
    ['hour', 3600],
    ['minute', 60],
];

const relative = new Intl.RelativeTimeFormat('en', { numeric: 'auto' });

/** "3 hours ago" for a Unix timestamp in seconds. */
export function timeAgo(unix: number | null | undefined): string {
    if (!unix) {
        return 'never';
    }

    const seconds = Math.round(unix - Date.now() / 1000);

    for (const [unit, size] of units) {
        if (Math.abs(seconds) >= size) {
            return relative.format(Math.round(seconds / size), unit);
        }
    }

    return 'just now';
}

/** "42 s", "3 min 05 s", "1 h 12 min". */
export function formatDuration(seconds: number | null | undefined): string {
    if (seconds === null || seconds === undefined) {
        return '';
    }

    if (seconds < 60) {
        return `${seconds} s`;
    }

    if (seconds < 3600) {
        return `${Math.floor(seconds / 60)} min ${String(seconds % 60).padStart(2, '0')} s`;
    }

    return `${Math.floor(seconds / 3600)} h ${String(Math.floor((seconds % 3600) / 60)).padStart(2, '0')} min`;
}

/** "1 repository", "2 repositories". */
export const plural = (count: number, one: string, many: string): string => `${count} ${count === 1 ? one : many}`;

export function formatDate(unix: number): string {
    return new Date(unix * 1000).toLocaleDateString('en', { year: 'numeric', month: 'short', day: 'numeric' });
}

export function formatDateTime(unix: number): string {
    return new Date(unix * 1000).toLocaleString('en', { dateStyle: 'medium', timeStyle: 'medium' });
}

export function formatBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    if (bytes < 1024 * 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`;
    }

    return `${(bytes / 1024 / 1024).toFixed(1)} MB`;
}

/** Copy text and report whether the browser allowed it. */
export async function copyText(text: string): Promise<boolean> {
    try {
        await navigator.clipboard.writeText(text);

        return true;
    } catch {
        return false;
    }
}
