import type { PageProps } from '@inertiajs/core';
import type { LucideIcon } from 'lucide-vue-next';

export interface Auth {
    user: User;
    roles: string[];
    permissions: string[];
    /** Named as an Approval Person in Organization settings. */
    approvalPerson?: boolean;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    href: string;
    icon?: LucideIcon;
    isActive?: boolean;
    /** permission required to see this item (owner sees everything) */
    permission?: string;
}

/** Inertia shared props — intersect PageProps so usePage<SharedData>() gets the string index signature. */
export type SharedData = PageProps & {
    name: string;
    companyPad?: {
        name: string;
        address: string;
        phone: string;
        email: string;
        tax_id: string;
        logo_url: string;
    };
    quote: { message: string; author: string };
    auth: Auth;
    modules: string[];
    locale: string;
    locales: Record<string, string>;
    flash: { success?: string | null; error?: string | null; created_department?: string | null; created_type?: string | null; created_vendor?: number | null };
    ziggy: {
        location: string;
        url: string;
        port: null | number;
        defaults: Record<string, unknown>;
        routes: Record<string, string>;
    };
};

export interface User {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
}

export type BreadcrumbItemType = BreadcrumbItem;
