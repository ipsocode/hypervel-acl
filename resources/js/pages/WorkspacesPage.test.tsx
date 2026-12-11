import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, expect, it, vi } from 'vitest';

import type { Api } from '../api';
import type { Boot } from '../types';
import { AclContext } from '../ui';
import WorkspacesPage from './WorkspacesPage';

afterEach(cleanup);

const boot: Boot = { path: '/acl-admin', workspaces: true, workspaceModel: true, workspaceParent: 'parent_id', teamInherit: 'inherit_id', tenant: false, guards: ['web'], workspace: null };

it('gives the root no delete control and every other workspace one', async () => {
    const root = { id: 1, name: 'Home', kind: null, tenant: null, parent_id: null, meta: null };
    const north = { id: 2, name: 'North', kind: null, tenant: null, parent_id: 1, meta: null };
    const api: Api = {
        get: vi.fn(async (url: string) => ({ data: url === 'workspaces' ? [root, north] : { workspaces: [] } })) as Api['get'],
        post: vi.fn(),
        put: vi.fn(),
        patch: vi.fn(),
        delete: vi.fn(),
        setWorkspace: vi.fn(),
        setTenant: vi.fn(),
    };

    render(
        <AclContext.Provider value={{ api, boot }}>
            <WorkspacesPage />
        </AclContext.Provider>,
    );

    expect(await screen.findByText('North')).toBeTruthy();
    expect(screen.getAllByRole('button', { name: 'Delete' })).toHaveLength(1);
});
