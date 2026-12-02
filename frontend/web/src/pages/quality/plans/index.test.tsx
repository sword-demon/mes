import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { App as AntdApp } from 'antd';
import { act } from 'react';
import { createRoot } from 'react-dom/client';
import type { Root } from 'react-dom/client';
import { afterEach, expect, it } from 'vitest';
import QualityPlansPage from './index';
import { http } from '@/api/client';
import { useAuthStore } from '@/stores/auth';
import { currentUserFixture } from '@/test/fixtures';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;
window.matchMedia ??= ((query: string) => ({
    matches: false, media: query, onchange: null,
    addListener() {}, removeListener() {}, addEventListener() {}, removeEventListener() {},
    dispatchEvent: () => false,
})) as unknown as typeof window.matchMedia;
globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
};

let root: Root;
let client: QueryClient;
const originalAdapter = http.defaults.adapter;

const plan = {
    id: 1,
    code: 'QP-001',
    name: '装配过程检验',
    product: { id: 1, code: 'P001', name: '电机' },
    inspection_type: 'ipqc',
    inspection_type_label: 'IPQC 过程检验',
    process: { id: 1, code: 'OP10', name: '装配' },
    version: 'V1',
    valid_from: '2026-11-01',
    valid_to: null,
    is_active: true,
    remark: null,
    items: [{
        inspection_item_id: 1,
        code: 'TEMP',
        name: '工作温度',
        unit: '℃',
        standard_value: '25.000',
        min_value: '-10.000',
        max_value: '60.000',
        sort_order: 0,
    }],
    overlapping_plans: [],
    created_at: '2026-11-01T00:00:00Z',
    updated_at: '2026-11-01T00:00:00Z',
};

async function render(permissions: string[]) {
    useAuthStore.setState({ token: 'token', user: currentUserFixture({ permissions }) });
    const container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
    client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    http.defaults.adapter = async (config) => ({
        config,
        status: 200,
        statusText: 'OK',
        headers: {},
        data: {
            code: 200,
            data: config.url === '/quality/quality-plans/options'
                ? {
                    products: [plan.product],
                    processes: [{ id: 1, code: 'OP10', name: '装配', requires_inspection: true }],
                    inspection_items: plan.items,
                }
                : {
                    items: [plan],
                    meta: { current_page: 1, per_page: 15, total: 1, last_page: 1 },
                },
        },
    });
    await act(async () => {
        root.render(<QueryClientProvider client={client}><AntdApp><QualityPlansPage /></AntdApp></QueryClientProvider>);
    });
    await act(async () => { await new Promise((resolve) => setTimeout(resolve, 30)); });
}

afterEach(async () => {
    await act(async () => root?.unmount());
    client?.clear();
    http.defaults.adapter = originalAdapter;
    document.body.innerHTML = '';
});

it('lists plans with scope, validity and items for readers', async () => {
    await render(['quality.plans.index']);

    expect(document.body.textContent).toContain('QP-001');
    expect(document.body.textContent).toContain('装配过程检验');
    expect(document.body.textContent).toContain('IPQC 过程检验');
    expect(document.body.textContent).toContain('2026-11-01 ~ 长期');
    expect(document.body.textContent).toContain('工作温度');
    expect(document.body.textContent).not.toContain('新增质检计划');
    expect(document.body.textContent).not.toContain('编辑');
});

it('offers creation to planners and explains the scope rule', async () => {
    await render(['quality.plans.index', 'quality.plans.create']);

    expect(document.body.textContent).toContain('新增质检计划');
    expect(document.body.textContent).toContain('产品 + 检验类型 + 工序');
});

it('explains the empty state without the plan permission', async () => {
    await render([]);

    expect(document.body.textContent).toContain('暂无质检计划查看权限');
});
