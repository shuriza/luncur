import { Link } from '@inertiajs/react';
import {
    Blocks,
    ExternalLink,
    HardDrive,
    LayoutGrid,
    LayoutTemplate,
    MessageCircle,
    Table2,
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
import type { NavItem } from '@/types';

const mainNavItems: NavItem[] = [
    { title: 'Proyek', href: dashboard(), icon: LayoutGrid },
    { title: 'Template', href: '/dashboard#templates', icon: LayoutTemplate },
    { title: 'Integrasi', href: '/dashboard#integrations', icon: Blocks },
];

const footerNavItems: NavItem[] = [
    { title: 'WhatsApp', href: 'https://wa.me/', icon: MessageCircle },
    {
        title: 'Google Forms',
        href: 'https://forms.google.com/',
        icon: ExternalLink,
    },
    {
        title: 'Google Sheets',
        href: 'https://sheets.google.com/',
        icon: Table2,
    },
    {
        title: 'Google Drive',
        href: 'https://drive.google.com/',
        icon: HardDrive,
    },
];

export function AppSidebar() {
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
                <NavMain items={mainNavItems} />
            </SidebarContent>
            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
