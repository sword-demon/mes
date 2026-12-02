import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { App, Button, Empty, Popconfirm, Select, Space, Table, Tag, Typography } from 'antd';
import { useState } from 'react';
import Can from '@/components/can';
import {
    INSPECTION_TYPES,
    createQualityPlan,
    getQualityPlanOptions,
    listQualityPlans,
    updateQualityPlan,
} from '@/api/quality';
import type { InspectionType, QualityPlan, QualityPlanPayload } from '@/api/quality';
import { useAuthStore } from '@/stores/auth';
import { ApiRequestError } from '@/utils/api-error';
import { can } from '@/utils/permission';
import QualityPlanModal from './modal';

const typeColor = (type: InspectionType) => INSPECTION_TYPES.find((item) => item.value === type)?.color;

/** PUT replaces the whole plan, so a status toggle must resend every field. */
function planPayload(plan: QualityPlan): QualityPlanPayload {
    return {
        code: plan.code,
        name: plan.name,
        product_id: plan.product.id,
        inspection_type: plan.inspection_type,
        process_id: plan.process?.id ?? null,
        version: plan.version,
        valid_from: plan.valid_from,
        valid_to: plan.valid_to,
        is_active: plan.is_active,
        remark: plan.remark,
        items: plan.items.map((item) => item.inspection_item_id),
    };
}

export default function QualityPlansPage() {
    const { message } = App.useApp();
    const queryClient = useQueryClient();
    const user = useAuthStore((state) => state.user);
    const canRead = can(user, 'quality.plans.index');
    const [page, setPage] = useState(1);
    const [productId, setProductId] = useState<number>();
    const [type, setType] = useState<InspectionType>();
    const [active, setActive] = useState<boolean>();
    const [editing, setEditing] = useState<{ mode: 'create' } | { mode: 'edit'; record: QualityPlan } | null>(null);

    const options = useQuery({
        queryKey: ['quality.plans', 'options'],
        queryFn: getQualityPlanOptions,
        enabled: canRead,
    });
    const plans = useQuery({
        queryKey: ['quality.plans', 'list', page, productId, type, active],
        queryFn: () => listQualityPlans({ page, product_id: productId, inspection_type: type, is_active: active }),
        enabled: canRead,
    });

    const invalidate = () => queryClient.invalidateQueries({ queryKey: ['quality.plans'] });
    const showError = (error: unknown) =>
        message.error(error instanceof ApiRequestError ? error.message : '操作失败');

    const save = useMutation({
        mutationFn: (payload: QualityPlanPayload) => editing?.mode === 'edit'
            ? updateQualityPlan(editing.record.id, payload)
            : createQualityPlan(payload),
        onSuccess: async (plan) => {
            await invalidate();
            message.success('已保存');
            setEditing(null);

            if (plan.overlapping_plans.length > 0) {
                message.warning(`该计划与 ${plan.overlapping_plans.length} 个有效期重叠的计划同时生效，任务将取生效日期最新的一条`);
            }
        },
        onError: showError,
    });

    const disable = useMutation({
        mutationFn: (plan: QualityPlan) => updateQualityPlan(plan.id, { ...planPayload(plan), is_active: false }),
        onSuccess: async () => {
            await invalidate();
            message.success('已停用');
        },
        onError: showError,
    });

    if (!canRead) {
        return <Empty description="暂无质检计划查看权限" />;
    }

    return (
        <>
            <Space className="mb-4 w-full justify-between" wrap>
                <div>
                    <Typography.Title level={4} className="mb-0!">质检计划</Typography.Title>
                    <Typography.Text type="secondary">
                        按产品 + 检验类型 + 工序匹配计划，任务项在创建时快照标准范围
                    </Typography.Text>
                </div>
                <Can code="quality.plans.create">
                    <Button type="primary" onClick={() => setEditing({ mode: 'create' })}>新增质检计划</Button>
                </Can>
            </Space>

            <Space className="mb-4" wrap>
                <Select
                    allowClear
                    showSearch
                    optionFilterProp="label"
                    placeholder="产品"
                    style={{ width: 220 }}
                    loading={options.isLoading}
                    value={productId}
                    onChange={(value) => { setProductId(value); setPage(1); }}
                    options={(options.data?.products ?? []).map((product) => ({
                        value: product.id,
                        label: `${product.code} ${product.name}`,
                    }))}
                />
                <Select
                    allowClear
                    placeholder="检验类型"
                    style={{ width: 160 }}
                    value={type}
                    onChange={(value) => { setType(value); setPage(1); }}
                    options={INSPECTION_TYPES.map(({ value, label }) => ({ value, label }))}
                />
                <Select
                    allowClear
                    placeholder="状态"
                    style={{ width: 120 }}
                    value={active}
                    onChange={(value) => { setActive(value); setPage(1); }}
                    options={[
                        { value: true, label: '启用' },
                        { value: false, label: '停用' },
                    ]}
                />
            </Space>

            <Table<QualityPlan>
                rowKey="id"
                loading={plans.isLoading}
                dataSource={plans.data?.items ?? []}
                pagination={{
                    current: page,
                    pageSize: plans.data?.meta.per_page ?? 15,
                    total: plans.data?.meta.total ?? 0,
                    onChange: setPage,
                    showSizeChanger: false,
                }}
                columns={[
                    {
                        title: '计划',
                        render: (_, plan) => (
                            <Space direction="vertical" size={0}>
                                <Typography.Text>{plan.code}</Typography.Text>
                                <Typography.Text type="secondary">{plan.name}</Typography.Text>
                            </Space>
                        ),
                    },
                    {
                        title: '产品',
                        render: (_, plan) => plan.product?.name ?? '—',
                    },
                    {
                        title: '类型',
                        width: 140,
                        render: (_, plan) => (
                            <Tag color={typeColor(plan.inspection_type)}>{plan.inspection_type_label}</Tag>
                        ),
                    },
                    {
                        title: '工序',
                        render: (_, plan) => plan.process?.name ?? '—',
                    },
                    {
                        title: '版本 / 有效期',
                        render: (_, plan) => (
                            <Space direction="vertical" size={0}>
                                <Typography.Text>{plan.version}</Typography.Text>
                                <Typography.Text type="secondary">
                                    {plan.valid_from} ~ {plan.valid_to ?? '长期'}
                                </Typography.Text>
                            </Space>
                        ),
                    },
                    {
                        title: '检验项目',
                        render: (_, plan) => plan.items.map((item) => item.name).filter(Boolean).join('、') || '—',
                    },
                    {
                        title: '状态',
                        width: 90,
                        render: (_, plan) => (
                            <Tag color={plan.is_active ? 'green' : 'default'}>{plan.is_active ? '启用' : '停用'}</Tag>
                        ),
                    },
                    {
                        title: '操作',
                        width: 140,
                        render: (_, plan) => (
                            <Space>
                                <Can code="quality.plans.update">
                                    <Button type="link" onClick={() => setEditing({ mode: 'edit', record: plan })}>
                                        编辑
                                    </Button>
                                </Can>
                                {plan.is_active && (
                                    <Can code="quality.plans.update">
                                        <Popconfirm
                                            title="停用后不会再自动创建检验任务"
                                            okText="停用"
                                            cancelText="取消"
                                            onConfirm={() => disable.mutate(plan)}
                                        >
                                            <Button type="link" danger>停用</Button>
                                        </Popconfirm>
                                    </Can>
                                )}
                            </Space>
                        ),
                    },
                ]}
            />

            {editing && (
                <QualityPlanModal
                    plan={editing.mode === 'edit' ? editing.record : null}
                    options={options.data}
                    saving={save.isPending}
                    onSave={(payload) => save.mutate(payload)}
                    onClose={() => setEditing(null)}
                />
            )}
        </>
    );
}
