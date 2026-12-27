import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { App as AntdApp } from 'antd';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import Factories from './index';
import { http } from '@/api/client';
import { useAuthStore } from '@/stores/auth';
import { currentUserFixture } from '@/test/fixtures';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

window.matchMedia ??= ((query: string) => ({
    matches: false,
    media: query,
    onchange: null,
    addListener: () => undefined,
    removeListener: () => undefined,
    addEventListener: () => undefined,
    removeEventListener: () => undefined,
    dispatchEvent: () => false,
})) as unknown as typeof window.matchMedia;

// antd's Popconfirm measures its anchor with ResizeObserver, which jsdom lacks.
globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
};

type Call = { method: string; url: string; body?: unknown };

let calls: Call[] = [];
let root: ReturnType<typeof createRoot>;

async function renderPage() {
    const container = document.createElement('div');
    document.body.append(container);

    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

    await act(async () => {
        root = createRoot(container);
        root.render(
            <QueryClientProvider client={queryClient}>
                <AntdApp>
                    <Factories />
                </AntdApp>
            </QueryClientProvider>,
        );
    });

    // Let the list query resolve and paint.
    await act(async () => {
        await new Promise((resolve) => setTimeout(resolve, 0));
    });

    return container;
}

describe('工厂管理页', () => {
    beforeEach(() => {
        calls = [];
        http.defaults.adapter = async (config) => {
            calls.push({
                method: config.method ?? 'get',
                url: config.url ?? '',
                body: config.data ? JSON.parse(String(config.data)) : undefined,
            });

            const data = {
                items: [
                    {
                        id: 7,
                        code: 'FAC01',
                        name: '演示工厂',
                        address: null,
                        contact: '张工',
                        phone: null,
                        status: true,
                    },
                    { id: 8, code: 'FAC02', name: '二号工厂', contact: null, status: false },
                ],
                meta: { current_page: 1, per_page: 15, total: 2, last_page: 1 },
            };

            return {
                data: { code: 200, message: 'success', data, timestamp: 0 },
                status: 200,
                statusText: '',
                headers: {},
                config,
            };
        };
    });

    afterEach(() => {
        act(() => root?.unmount());
        document.body.innerHTML = '';
    });

    it('切换工厂后只显示并提交当前记录的字段', async () => {
        useAuthStore.setState({
            token: 'token',
            user: currentUserFixture({ permissions: ['basic.factories.index', 'button.basic.factories.update'] }),
        });
        const container = await renderPage();
        const edit = container.querySelectorAll<HTMLButtonElement>('button.ant-btn-link:not(.ant-btn-dangerous)');
        const field = (name: string) => document.querySelector<HTMLInputElement>(`#${name}`)!;

        await act(async () => edit[0].click());
        expect(field('contact').value).toBe('张工');
        await act(async () => document.querySelector<HTMLButtonElement>('.ant-modal-close')!.click());
        await act(async () => edit[1].click());
        expect(field('code').value).toBe('FAC02');
        expect(field('contact').value).toBe('');
        expect(field('status').getAttribute('aria-checked')).toBe('false');

        await act(async () => document.querySelector<HTMLButtonElement>('.ant-modal-footer .ant-btn-primary')!.click());
        expect(calls.find((call) => call.method === 'put')).toMatchObject({
            url: '/basic-data/factories/8',
            body: { code: 'FAC02', name: '二号工厂', status: false },
        });
    });

    it('hides the create button and row actions without permissions', async () => {
        useAuthStore.setState({
            token: 'token',
            user: currentUserFixture({ permissions: ['basic.factories.index'] }),
        });

        await renderPage();

        expect(document.body.textContent).toContain('FAC01');
        expect(document.body.textContent).not.toContain('新增');
        expect([...document.querySelectorAll('button')].some((button) => button.textContent === '停用')).toBe(false);
        expect(document.body.textContent).not.toContain('删除');
    });

    it('shows delete only with the delete permission and sends a DELETE', async () => {
        useAuthStore.setState({
            token: 'token',
            user: currentUserFixture({
                permissions: ['basic.factories.index', 'button.basic.factories.delete'],
            }),
        });

        await renderPage();

        expect(document.body.textContent).toContain('删除');
        expect([...document.querySelectorAll('button')].some((button) => button.textContent === '停用')).toBe(false);

        await act(async () => {
            document.body.querySelector<HTMLButtonElement>('button.ant-btn-dangerous')?.click();
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        await act(async () => {
            document.body.querySelector<HTMLButtonElement>('.ant-popconfirm-buttons .ant-btn-primary')?.click();
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        const del = calls.find((call) => call.method === 'delete');

        expect(del?.url).toBe('/basic-data/factories/7');
    });

    it('disables a factory through a PUT that only flips status', async () => {
        useAuthStore.setState({
            token: 'token',
            user: currentUserFixture({
                permissions: ['basic.factories.index', 'button.basic.factories.update'],
            }),
        });

        await renderPage();

        await act(async () => {
            document.body.querySelector<HTMLButtonElement>('button.ant-btn-dangerous')?.click();
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        await act(async () => {
            document.body.querySelector<HTMLButtonElement>('.ant-popconfirm-buttons .ant-btn-primary')?.click();
            await new Promise((resolve) => setTimeout(resolve, 0));
        });

        const put = calls.find((call) => call.method === 'put');

        expect(put?.url).toBe('/basic-data/factories/7');
        expect(put?.body).toEqual({ status: false });
    });
});
