import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { Archive, ArrowUpCircle, Fingerprint, FolderGit2, Package, Rocket, Server, ShieldCheck, Users } from 'lucide-react';
import AppLogo from './app-logo';

const mainNavItems: NavItem[] = [
    {
        title: 'Projects',
        url: '/projects',
        icon: FolderGit2,
    },
    {
        title: 'Packages',
        url: '/packages',
        icon: Package,
    },
    {
        title: 'Deployments',
        url: '/deployments',
        icon: Rocket,
    },
    {
        title: 'Security',
        url: '/security',
        icon: ShieldCheck,
    },
];

/** What belongs to the whole server: administrators only. */
const serverNavItems = (backupsInTrouble: boolean): NavItem[] => [
    {
        title: 'People',
        url: '/people',
        icon: Users,
    },
    {
        title: 'Single sign-on',
        url: '/single-sign-on',
        icon: Fingerprint,
    },
    {
        title: 'Cipi servers',
        url: '/servers',
        icon: Server,
    },
    {
        title: 'Backups',
        url: '/backups',
        icon: Archive,
        alert: backupsInTrouble ? 'The backups need a look' : undefined,
    },
    {
        title: 'Updates',
        url: '/updates',
        icon: ArrowUpCircle,
    },
];

export function AppSidebar() {
    const { auth, backups_in_trouble } = usePage<SharedData>().props;

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href="/projects" prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
                {auth.user?.is_admin && <NavMain label="Server" items={serverNavItems(backups_in_trouble)} />}
            </SidebarContent>

            <SidebarFooter>
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
