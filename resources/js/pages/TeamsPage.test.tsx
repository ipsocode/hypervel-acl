import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, expect, it, vi } from 'vitest';

import type { Api } from '../api';
import { ApiError } from '../api';
import type { Boot } from '../types';
import { AclContext } from '../ui';
import TeamsPage from './TeamsPage';

afterEach(cleanup);

const boot: Boot = { path: '/acl-admin', workspaces: false, workspaceModel: false, workspaceParent: null, teamInherit: 'inherit_id', tenant: false, guards: ['web'], workspace: null };

it('updates the team a failed save created instead of creating a second', async () => {
    const team = { id: 5, name: 'Ops', tenant: null, inherit_id: null, roles: [] };
    const roles = vi.fn().mockRejectedValueOnce(new ApiError(422, 'Invalid.', { roles: ['The role does not exist.'] })).mockResolvedValue({ data: team });
    const api: Api = {
        get: vi.fn(async (url: string) => ({ data: url === 'teams' ? [] : url === 'roles' ? [] : [] })) as Api['get'],
        post: vi.fn(async () => ({ data: team })) as Api['post'],
        put: vi.fn(async (url: string, body?: unknown) => (url.endsWith('/roles') ? roles(url, body) : { data: team })) as Api['put'],
        delete: vi.fn(),
        patch: vi.fn(),
        setWorkspace: vi.fn(),
        setTenant: vi.fn(),
    };

    render(
        <AclContext.Provider value={{ api, boot }}>
            <TeamsPage />
        </AclContext.Provider>,
    );

    await userEvent.click(await screen.findByRole('button', { name: 'New team' }));
    await userEvent.type(await screen.findByLabelText('Name'), 'Ops');
    await userEvent.click(screen.getByRole('button', { name: 'Save team' }));
    expect(await screen.findByText('The role does not exist.')).toBeTruthy();

    await userEvent.click(screen.getByRole('button', { name: 'Save team' }));

    await waitFor(() => expect(api.put).toHaveBeenCalledWith('teams/5', { name: 'Ops', inherit_id: null }));
    expect(api.post).toHaveBeenCalledTimes(1);
});

it('sends and shows the inherited team under a custom key', async () => {
    const parent = { id: 1, name: 'Base', tenant: null, parent_team_id: null, roles: [] };
    const child = { id: 2, name: 'Ops', tenant: null, parent_team_id: 1, roles: [] };
    const api: Api = {
        get: vi.fn(async (url: string) => ({ data: url === 'teams' ? [parent, child] : [] })) as Api['get'],
        post: vi.fn(),
        put: vi.fn(async () => ({ data: child })) as Api['put'],
        delete: vi.fn(),
        patch: vi.fn(),
        setWorkspace: vi.fn(),
        setTenant: vi.fn(),
    };

    render(
        <AclContext.Provider value={{ api, boot: { ...boot, teamInherit: 'parent_team_id' } }}>
            <TeamsPage />
        </AclContext.Provider>,
    );

    expect(await screen.findByText('inherits Base')).toBeTruthy();

    await userEvent.click(screen.getByRole('button', { name: /Ops/ }));
    await userEvent.click(await screen.findByRole('button', { name: 'Save team' }));

    await waitFor(() => expect(api.put).toHaveBeenCalledWith('teams/2', { name: 'Ops', parent_team_id: '1' }));
});

it('moves a member and updates the row, and shows why a move is refused', async () => {
    const north = { id: 7, name: 'North', kind: null };
    const south = { id: 9, name: 'South', kind: null };
    const refused = new ApiError(409, 'Refused.', { _: ['A user cannot hold org roles in workspaces that reference each other.'] });
    const patch = vi.fn().mockRejectedValueOnce(refused).mockResolvedValue({ data: { user: 5, workspace: south } });
    const api: Api = {
        get: vi.fn(async (url: string) => {
            if (url === 'teams') return { data: [{ id: 3, name: 'Ops', tenant: null, inherit_id: null, roles: [] }] };
            if (url === 'teams/3/users') return { data: [{ user: 5, workspace: north }] };
            if (url === 'workspaces') return { data: [{ id: 7, name: 'North', kind: null, tenant: null, parent_id: null, meta: null }, { id: 9, name: 'South', kind: null, tenant: null, parent_id: null, meta: null }] };

            return { data: [] };
        }) as Api['get'],
        post: vi.fn(),
        put: vi.fn(),
        patch: patch as Api['patch'],
        delete: vi.fn(),
        setWorkspace: vi.fn(),
        setTenant: vi.fn(),
    };

    render(
        <AclContext.Provider value={{ api, boot: { ...boot, workspaces: true, workspaceModel: true } }}>
            <TeamsPage />
        </AclContext.Provider>,
    );

    await userEvent.click(await screen.findByRole('button', { name: /Ops/ }));
    expect(await screen.findByText('in North')).toBeTruthy();

    await userEvent.click(screen.getByRole('button', { name: 'Move' }));
    await userEvent.selectOptions(await screen.findByRole('combobox', { name: 'Move to' }), '9');
    await userEvent.click(screen.getByRole('button', { name: 'Move member' }));

    // A refused move leaves the row as it was and says why.
    expect(await screen.findByText(/reference each other/)).toBeTruthy();
    expect(screen.getByText('in North')).toBeTruthy();

    await userEvent.click(screen.getByRole('button', { name: 'Move member' }));

    expect(await screen.findByText('in South')).toBeTruthy();
    expect(patch).toHaveBeenLastCalledWith('teams/3/users/5', { from: 7, to: '9' });
});
