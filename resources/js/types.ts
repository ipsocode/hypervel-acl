export interface Boot {
    path: string;
    workspaces: boolean;
    workspace: number | string | null;
    workspaceModel: boolean;
    workspaceParent: string | null;
    teamInherit: string;
    tenant: boolean;
    guards: string[];
}

export interface Role {
    id: number | string;
    name: string;
    guard_name: string;
    permissions?: string[];
    denied?: string[];
}

export interface Permission {
    id: number | string;
    name: string;
    guard_name: string;
}

export interface Team {
    id: number | string;
    name: string;
    tenant: number | string | null;
    roles: string[];
    [inherit: string]: number | string | string[] | null;
}

export interface Workspace {
    id: number | string;
    name: string;
    kind: string | null;
    tenant: number | string | null;
    parent_id: number | string | null;
    meta: Record<string, unknown> | null;
}

export interface WorkspaceRef {
    id: number | string;
    name: string | null;
    kind: string | null;
}

export interface OrgRole {
    team: { id: number | string; name: string | null };
    workspace: WorkspaceRef | null;
}

export interface ReachWorkspace extends WorkspaceRef {
    parent_id: number | string | null;
    depth: number;
    org_role_workspace_id: number | string | null;
}

export interface Reach {
    tenants?: Array<number | string>;
    org_roles: OrgRole[];
    workspaces: ReachWorkspace[];
    current: { tenant: number | string | null; workspace: number | string | null; team: number | string | null };
    switch: { tenant: boolean; workspace: boolean };
}

export interface Member {
    user: number | string;
    workspace: WorkspaceRef | null;
}

export type Errors = Record<string, string[]>;
