import { Alert, DatePicker, Form, Input, Modal, Radio, Select, Switch } from 'antd';
import dayjs from 'dayjs';
import type { Dayjs } from 'dayjs';
import { useMemo } from 'react';
import type { QualityPlan, QualityPlanOptions, QualityPlanPayload } from '@/api/quality';

type FormValues = {
    code: string;
    name: string;
    product_id: number;
    inspection_type: QualityPlan['inspection_type'];
    process_id?: number | null;
    version: string;
    valid_from: Dayjs;
    valid_to?: Dayjs | null;
    is_active: boolean;
    remark?: string | null;
    items: number[];
};

export default function QualityPlanModal({
    plan,
    options,
    saving,
    onSave,
    onClose,
}: {
    plan: QualityPlan | null;
    options?: QualityPlanOptions;
    saving: boolean;
    onSave: (payload: QualityPlanPayload) => void;
    onClose: () => void;
}) {
    const [form] = Form.useForm<FormValues>();
    const type = Form.useWatch('inspection_type', form) ?? plan?.inspection_type ?? 'ipqc';

    const processes = useMemo(
        () => (options?.processes ?? []).filter((process) => process.requires_inspection),
        [options],
    );

    return (
        <Modal
            open
            width={640}
            title={plan ? '编辑质检计划' : '新增质检计划'}
            okText="保存"
            confirmLoading={saving}
            onCancel={onClose}
            onOk={() => form.submit()}
        >
            <Form<FormValues>
                form={form}
                layout="vertical"
                initialValues={plan ? {
                    code: plan.code,
                    name: plan.name,
                    product_id: plan.product.id,
                    inspection_type: plan.inspection_type,
                    process_id: plan.process?.id ?? null,
                    version: plan.version,
                    valid_from: dayjs(plan.valid_from),
                    valid_to: plan.valid_to ? dayjs(plan.valid_to) : null,
                    is_active: plan.is_active,
                    remark: plan.remark,
                    items: plan.items.map((item) => item.inspection_item_id),
                } : { inspection_type: 'ipqc', is_active: true, valid_from: dayjs() }}
                onValuesChange={(changed) => {
                    if ('inspection_type' in changed) {
                        form.setFieldValue('process_id', changed.inspection_type === 'ipqc' ? undefined : null);
                    }
                }}
                onFinish={(values) => onSave({
                    code: values.code,
                    name: values.name,
                    product_id: values.product_id,
                    inspection_type: values.inspection_type,
                    process_id: values.inspection_type === 'ipqc' ? (values.process_id ?? null) : null,
                    version: values.version,
                    valid_from: values.valid_from.format('YYYY-MM-DD'),
                    valid_to: values.valid_to ? values.valid_to.format('YYYY-MM-DD') : null,
                    is_active: values.is_active ?? true,
                    remark: values.remark ?? null,
                    items: values.items,
                })}
            >
                {plan && plan.overlapping_plans.length > 0 && (
                    <Alert
                        type="warning"
                        showIcon
                        className="mb-4"
                        message="有效期与其他启用计划重叠"
                        description={`同时生效时按生效日期最新优先，当前重叠：${plan.overlapping_plans.map((item) => `${item.code} ${item.version}`).join('、')}`}
                    />
                )}
                <div className="grid grid-cols-2 gap-x-4">
                    <Form.Item name="code" label="计划编码" rules={[{ required: true, message: '请填写计划编码' }]}>
                        <Input maxLength={64} />
                    </Form.Item>
                    <Form.Item name="name" label="计划名称" rules={[{ required: true, message: '请填写计划名称' }]}>
                        <Input maxLength={128} />
                    </Form.Item>
                    <Form.Item name="product_id" label="产品" rules={[{ required: true, message: '请选择产品' }]}>
                        <Select
                            showSearch
                            optionFilterProp="label"
                            loading={!options}
                            options={(options?.products ?? []).map((product) => ({
                                value: product.id,
                                label: `${product.code} ${product.name}`,
                            }))}
                        />
                    </Form.Item>
                    <Form.Item name="inspection_type" label="检验类型" rules={[{ required: true }]}>
                        <Radio.Group
                            options={[
                                { value: 'ipqc', label: 'IPQC 过程检验' },
                                { value: 'oqc', label: 'OQC 出货检验' },
                            ]}
                        />
                    </Form.Item>
                    {type === 'ipqc' && (
                        <Form.Item
                            name="process_id"
                            label="工序"
                            rules={[{ required: true, message: '请选择工序' }]}
                            extra="IPQC 按「产品 + 工序」匹配生效计划"
                        >
                            <Select
                                showSearch
                                optionFilterProp="label"
                                options={processes.map((process) => ({
                                    value: process.id,
                                    label: `${process.code} ${process.name}`,
                                }))}
                            />
                        </Form.Item>
                    )}
                    <Form.Item name="version" label="版本" rules={[{ required: true, message: '请填写版本' }]}>
                        <Input maxLength={32} placeholder="如 V1" />
                    </Form.Item>
                    <Form.Item name="valid_from" label="生效日期" rules={[{ required: true, message: '请选择生效日期' }]}>
                        <DatePicker className="w-full" />
                    </Form.Item>
                    <Form.Item name="valid_to" label="失效日期">
                        <DatePicker className="w-full" placeholder="留空表示长期有效" />
                    </Form.Item>
                    <Form.Item name="is_active" label="启用" valuePropName="checked">
                        <Switch />
                    </Form.Item>
                </div>
                <Form.Item
                    name="items"
                    label="检验项目"
                    rules={[{ required: true, message: '请至少选择一个检验项目' }]}
                >
                    <Select
                        mode="multiple"
                        showSearch
                        optionFilterProp="label"
                        loading={!options}
                        placeholder="选择检验项目，创建任务时快照其标准范围"
                        options={(options?.inspection_items ?? []).map((item) => ({
                            value: item.id,
                            label: `${item.code} ${item.name}（${item.min_value ?? '-'} ~ ${item.max_value ?? '-'} ${item.unit}）`,
                        }))}
                    />
                </Form.Item>
                <Form.Item name="remark" label="备注">
                    <Input.TextArea rows={2} maxLength={255} />
                </Form.Item>
            </Form>
        </Modal>
    );
}
