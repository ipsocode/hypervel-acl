import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, expect, it, vi } from 'vitest';

import Acl from './Acl';
import type { Api } from './api';
import { createApi } from './api';
import type { Boot, Reach } from './types';

vi.mock('./api', async (original) => ({ ...(await original<typeof import('./api')>()), createApi: vi.fn() }));

afterEach(() => {
    cleanup();
    vi.mocked(createApi).mockReset();
});

const boot: Boot = { path: '/acl-admin', workspaces: true, workspaceModel: true, workspaceParent: 'parent_id', teamInherit: 'inherit_id', tenant: true, guards: ['web'], workspace: null };

const workspace = (id: number, name: string, depth: number) => ({ id, name, kind: null, parent_id: depth === 0 ? null : 1, depth, org_role_workspace_id: 1 });

function reachOf(overrides: Partial<Reach>): Reach {
    return {
        tenants: ['acme'],
        org_roles: [],
        workspaces: [workspace(1, 'Corporate', 0)],
        current: { tenant: 'acme', workspace: 1, team: 1 },
        switch: { tenant: false, workspace: false },
        ...overrides,
    };
}

function mount(reach: Reach | Error) {
    const api: Api = {
        get: vi.fn(async (url: string) => {
            if (url === 'reach') {
                if (reach instanceof Error) throw reach;

                return { data: reach };
            }

            return { data: [] };
        }) as Api['get'],
        post: vi.fn(),
        put: vi.fn(),
        patch: vi.fn(),
        delete: vi.fn(),
        setWorkspace: vi.fn(),
        setTenant: vi.fn(),
    };

    vi.mocked(createApi).mockReturnValue(api);
    render(<Acl boot={boot} pathname="/acl-admin/roles" navigate={vi.fn()} />);

    return api;
}

it('shows the tenant and workspace as text when there is one of each', async () => {
    mount(reachOf({}));

    expect(await screen.findByText('Corporate')).toBeTruthy();
    expect(screen.queryByRole('combobox', { name: 'Tenant' })).toBeNull();
    expect(screen.queryByRole('combobox', { name: 'Workspace' })).toBeNull();
});

it('offers the switchers when there are two tenants and two workspaces', async () => {
    mount(reachOf({ tenants: ['acme', 'globex'], workspaces: [workspace(1, 'Corporate', 0), workspace(2, 'North', 1)], switch: { tenant: true, workspace: true } }));

    expect(await screen.findByRole('combobox', { name: 'Tenant' })).toBeTruthy();
    expect(screen.getByRole('combobox', { name: 'Workspace' })).toBeTruthy();
});

it('sends the chosen workspace and reloads, and a chosen tenant forgets the workspace', async () => {
    const api = mount(reachOf({ tenants: ['acme', 'globex'], workspaces: [workspace(1, 'Corporate', 0), workspace(2, 'North', 1)], switch: { tenant: true, workspace: true } }));

    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Workspace' }), '2');
    expect(api.setWorkspace).toHaveBeenLastCalledWith('2');
    await waitFor(() => expect(vi.mocked(api.get).mock.calls.filter(([url]) => url === 'reach')).toHaveLength(2));

    await userEvent.selectOptions(screen.getByRole('combobox', { name: 'Tenant' }), 'globex');
    expect(api.setTenant).toHaveBeenCalledWith('globex');
    expect(api.setWorkspace).toHaveBeenLastCalledWith('');
});

it('shows no switcher to a user the reach is not open to', async () => {
    mount(new Error('Forbidden'));

    await waitFor(() => expect(screen.queryByText('Workspace')).toBeNull());
});
