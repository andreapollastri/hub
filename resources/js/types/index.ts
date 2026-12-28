import { LucideIcon } from 'lucide-react';

export interface Auth {
    user: User;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
    /** What needs a look there, for the mark beside the name. */
    alert?: string;
}

export interface SharedData {
    name: string;
    /** The release of this Hub, for whoever is signed in. */
    version: string | null;
    quote: { message: string; author: string };
    auth: Auth;
    has_ssh_keys: boolean;
    /** For administrators: a destination of the backups fails, or got none for days. */
    backups_in_trouble: boolean;
    /** An access token that was just made: only this page can show it. */
    new_token: string | null;
    /** A link for an invitation or a new password, just made. */
    secret_link: { title: string; until: string | null; link: string | null; mailed: boolean } | null;
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    is_admin?: boolean;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown; // This allows for additional properties...
}
