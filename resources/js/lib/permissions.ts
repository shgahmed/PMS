export interface PermissionItem {
    name: string;
    action: string;
}

export interface ResourceGroup {
    resource: string;
    permissions: PermissionItem[];
}

export interface ModuleGroup {
    module: string;
    resources: ResourceGroup[];
}

/** "site_report" -> "Site report" */
export const humanize = (value: string): string => {
    const text = value.replace(/[._]/g, ' ');
    return text.charAt(0).toUpperCase() + text.slice(1);
};

/** Every permission name inside a module / resource group. */
export const namesOf = (group: ModuleGroup | ResourceGroup): string[] =>
    'resources' in group ? group.resources.flatMap((r) => r.permissions.map((p) => p.name)) : group.permissions.map((p) => p.name);
