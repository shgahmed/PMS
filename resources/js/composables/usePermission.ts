import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';

export function usePermission() {
    const page = usePage<SharedData>();

    const can = (permission: string): boolean => page.props.auth.permissions?.includes(permission) ?? false;
    const denied = (permission: string): boolean =>
        ((page.props.auth as { deniedPermissions?: string[] }).deniedPermissions ?? []).includes(permission);
    const canInventory = (permission: 'core.inventory.receive' | 'core.inventory.issue' | 'core.inventory.count'): boolean =>
        !denied(permission) && (can(permission) || can('core.inventory.manage'));
    const hasModule = (module: string): boolean => page.props.modules?.includes(module) ?? false;
    const isApprovalPerson = (): boolean => !!page.props.auth.approvalPerson;

    return { can, denied, canInventory, hasModule, isApprovalPerson };
}
