<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChartColumn, History, Sparkles, Wallet } from '@lucide/vue';
import { computed } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { report } from '@/routes/admin';
import { index as credits } from '@/routes/credits';
import { create, index } from '@/routes/generations';
import type { NavItem } from '@/types';

const page = usePage();

const baseNavItems: NavItem[] = [
    {
        title: 'Generate',
        href: create(),
        icon: Sparkles,
    },
    {
        title: 'History',
        href: index(),
        icon: History,
    },
    {
        title: 'Credits',
        href: credits(),
        icon: Wallet,
    },
];

// Only admins (ADMIN_EMAILS) see the report link; the route is gated too.
const mainNavItems = computed<NavItem[]>(() =>
    page.props.auth.isAdmin
        ? [
              ...baseNavItems,
              { title: 'Admin report', href: report(), icon: ChartColumn },
          ]
        : baseNavItems,
);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="create()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
        </SidebarContent>

        <SidebarFooter>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
