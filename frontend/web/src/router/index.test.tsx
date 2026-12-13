import { act } from 'react';
import { createRoot } from 'react-dom/client';
import type { Root } from 'react-dom/client';
import { RouterProvider } from 'react-router';
import { afterEach, expect, it, vi } from 'vitest';
import { useAuthStore } from '@/stores/auth';
import { currentUserFixture } from '@/test/fixtures';
import { router } from './index';

const loaded = vi.hoisted(() => ({ dashboard: vi.fn(), users: vi.fn() }));

vi.mock('@/layouts/admin-layout', async () => {
    const { Outlet } = await import('react-router');

    return { default: () => <Outlet /> };
});
vi.mock('@/pages/login', () => ({ default: () => <div>登录页</div> }));
vi.mock('@/pages/dashboard', () => {
    loaded.dashboard();

    return { default: ({ view = 'overview' }: { view?: string }) => <div>看板：{view}</div> };
});
vi.mock('@/pages/system/users', () => {
    loaded.users();

    return { default: () => <div>用户管理页</div> };
});

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let root: Root | undefined;

afterEach(async () => {
    await act(async () => root?.unmount());
    root = undefined;
    useAuthStore.setState({ token: null, user: null });
    document.body.innerHTML = '';
});

it('loads authorized pages on demand and preserves dashboard views and permission redirects', async () => {
    expect(loaded.dashboard).not.toHaveBeenCalled();
    expect(loaded.users).not.toHaveBeenCalled();
    useAuthStore.setState({ token: null, user: null });
    const container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);

    await act(async () => {
        await router.navigate('/system/users');
        root!.render(<RouterProvider router={router} />);
    });

    expect(document.body.textContent).toContain('登录页');
    expect(loaded.users).not.toHaveBeenCalled();

    await act(async () => {
        useAuthStore.setState({
            token: 'token',
            user: currentUserFixture({
                menus: [{
                    id: 1, name: '生产趋势', path: '/dashboard/trend',
                    icon: null, parent_id: null, permission_id: null, sort: 0, children: [],
                }],
            }),
        });
        await router.navigate('/system/users');
    });

    expect(router.state.location.pathname).toBe('/403');
    expect(loaded.users).not.toHaveBeenCalled();

    await act(async () => { await router.navigate('/'); });

    await vi.waitFor(() => {
        expect(router.state.location.pathname).toBe('/dashboard/trend');
    });
    await act(async () => { await import('@/pages/dashboard'); });

    expect(document.body.textContent).toContain('看板：trend');
    expect(loaded.dashboard).toHaveBeenCalledTimes(1);
    expect(loaded.users).not.toHaveBeenCalled();

    await act(async () => {
        useAuthStore.setState({
            user: currentUserFixture({
                menus: [{
                    id: 1, name: '生产趋势', path: '/dashboard/trend',
                    icon: null, parent_id: null, permission_id: null, sort: 0, children: [],
                }, {
                    id: 2, name: '用户管理', path: '/system/users',
                    icon: null, parent_id: null, permission_id: null, sort: 0, children: [],
                }],
            }),
        });
    });

    await act(async () => {
        await router.navigate('/system/users');
        await import('@/pages/system/users');
    });

    expect(document.body.textContent).toContain('用户管理页');
    expect(loaded.users).toHaveBeenCalledTimes(1);
});
