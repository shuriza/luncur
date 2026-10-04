import { Link, usePage } from '@inertiajs/react';
import {
    Blocks,
    HardDrive,
    LayoutGrid,
    LayoutTemplate,
    ServerCog,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard } from '@/routes';
import { index as indexOperator } from '@/routes/operator';
import { index as indexStorage } from '@/routes/storage';
import type { NavItem } from '@/types';

const mainNavItems: NavItem[] = [
    { title: 'Proyek', href: dashboard(), icon: LayoutGrid },
    {
        title: 'Template',
        href: `${dashboard().url}#templates`,
        icon: LayoutTemplate,
    },
    { title: 'Integrasi', href: `${dashboard().url}#integrasi`, icon: Blocks },
    { title: 'Penyimpanan', href: indexStorage(), icon: HardDrive },
];

/**
 * Operator entry point.
 *
 * The route is already gated by the `operate` gate, so this only decides
 * whether an ordinary account is shown a door it cannot open.
 */
const operatorNavItem: NavItem = {
    title: 'Operator',
    href: indexOperator(),
    icon: ServerCog,
};

const footerNavItems: NavItem[] = [
    {
        title: 'Panduan penyimpanan',
        href: indexStorage(),
        icon: HardDrive,
    },
    {
        title: 'Integrasi',
        href: `${dashboard().url}#integrasi`,
        icon: Blocks,
    },
];

export function AppSidebar() {
    const { auth } = usePage().props;

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader className="pt-3">
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>
            <SidebarContent>
                <NavMain
                    items={
                        auth.canOperate
                            ? [...mainNavItems, operatorNavItem]
                            : mainNavItems
                    }
                />
            </SidebarContent>
            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
