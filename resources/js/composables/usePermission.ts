import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';

export function usePermission() {
    const page = usePage<SharedData>();

    const can = (permission: string): boolean => page.props.auth.permissions?.includes(permission) ?? false;
    const hasModule = (module: string): boolean => page.props.modules?.includes(module) ?? false;
    const isApprovalPerson = (): boolean => !!page.props.auth.approvalPerson;

    return { can, hasModule, isApprovalPerson };
}
