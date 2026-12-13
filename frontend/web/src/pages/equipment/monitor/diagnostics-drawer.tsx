import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Alert, App, Button, Descriptions, Drawer, Empty, Form, Input, InputNumber, List, Modal, Select, Space, Spin, Tag, Typography } from 'antd';
import { useState } from 'react';
import { getEquipmentDiagnostics, sendSimulatorCommand } from '@/api/equipment';
import type { SimulatorAction } from '@/api/equipment';
import { useAuthStore } from '@/stores/auth';
import { can } from '@/utils/permission';
import { businessTime } from '@/utils/datetime';

const actions = { restart: '重启模拟设备', adjust: '调整运行参数', recover: '故障恢复', fault: '注入模拟故障' };
const statuses = { pending: '执行中', succeeded: '执行成功', failed: '执行失败', timeout: '结果未知' };
const advice: Record<string, string> = {
    over_temperature: '检查散热与负载，降低温度设定；恢复后确认最新温度回到阈值以下。',
    over_speed: '检查转速设定与负载，降低转速；观察最新采样是否恢复正常。',
    over_pressure: '检查压力设定及管路，降低压力；观察最新采样是否恢复正常。',
    device_fault: '检查故障原因，模拟器可使用“故障恢复”重置正常参数。',
    device_silent: '检查模拟器容器、MQTT 连接和采集消费者；失联时控制结果可能未知。',
    equipment_message_failed: '检查设备消息格式、队列和失败消息记录。',
};

type Values = { action: SimulatorAction; reason: string; temperature: number; speed: number; pressure: number };

export default function DiagnosticsDrawer({ equipmentId, onClose }: { equipmentId: number; onClose: () => void }) {
    const { message, modal } = App.useApp();
    const client = useQueryClient();
    const [form] = Form.useForm<Values>();
    const [editing, setEditing] = useState(false);
    const action = Form.useWatch('action', form);
    const allowed = useAuthStore((state) => can(state.user, 'equipment.simulator.control'));
    const query = useQuery({
        queryKey: ['equipment', 'diagnostics', equipmentId],
        queryFn: () => getEquipmentDiagnostics(equipmentId),
        refetchInterval: 5000,
        refetchIntervalInBackground: false,
    });
    const command = useMutation({
        mutationFn: (values: Values) => sendSimulatorCommand(equipmentId, {
            request_id: crypto.randomUUID(), action: values.action, reason: values.reason,
            ...(values.action === 'adjust' ? { parameters: { temperature: values.temperature, speed: values.speed, pressure: values.pressure } } : {}),
        }),
        onSuccess: async (result) => {
            if (result.status === 'succeeded') {
                message.success(result.result_message);
            } else {
                message.warning(result.result_message ?? '请查看指令记录');
            }
            setEditing(false);
            await client.invalidateQueries({ queryKey: ['equipment'] });
        },
        onError: (error) => message.error(error.message),
    });
    const data = query.data;
    const busy = command.isPending || data?.commands.some((item) => item.status === 'pending');

    function submit(values: Values) {
        modal.confirm({
            title: `确认${actions[values.action]}？`,
            content: '操作仅作用于模拟器。重启进入待机；恢复将重置参数并运行。结果以设备回执为准。',
            onOk: () => command.mutateAsync(values).then(() => undefined),
        });
    }

    return (
        <Drawer title="设备问题诊断与控制" open width={760} onClose={onClose}>
            {query.isLoading ? <Spin /> : query.isError ? <Alert type="error" title={query.error.message} /> : data ? (
                <Space orientation="vertical" className="w-full" size="large">
                    <Descriptions column={2} bordered size="small">
                        <Descriptions.Item label="设备">{data.equipment.code} {data.equipment.name}</Descriptions.Item>
                        <Descriptions.Item label="运行状态">{data.equipment.status_label}</Descriptions.Item>
                        <Descriptions.Item label="连接状态">{data.equipment.connection_status_label}</Descriptions.Item>
                        <Descriptions.Item label="最后上报">{data.equipment.last_seen_at ? businessTime(data.equipment.last_seen_at).format('MM-DD HH:mm:ss') : '尚未上报'}</Descriptions.Item>
                        <Descriptions.Item label="最新温度">{data.equipment.latest_data?.temperature ?? '-'} ℃</Descriptions.Item>
                        <Descriptions.Item label="最新转速">{data.equipment.latest_data?.speed ?? '-'} rpm</Descriptions.Item>
                        <Descriptions.Item label="最新压力">{data.equipment.latest_data?.pressure ?? '-'} MPa</Descriptions.Item>
                    </Descriptions>
                    <Alert type="info" showIcon title="恢复验证" description="指令成功表示模拟器已执行；请继续核对最新上报的状态和指标。历史告警需在设备告警页按流程处理关闭。手动控制效果保持 60 秒，之后恢复随机状态模拟。" />
                    {data.control_supported && allowed ? (
                        <Button type="primary" disabled={busy || !data.equipment.enabled} onClick={() => { form.resetFields(); setEditing(true); }}>操作模拟器</Button>
                    ) : <Alert type="warning" title={data.control_supported ? '没有模拟器控制权限' : '该设备未启用模拟器控制'} />}
                    <Typography.Title level={5}>未关闭问题（最近 30 条）</Typography.Title>
                    <List dataSource={data.alarms} locale={{ emptyText: <Empty description="暂无未关闭告警" /> }} renderItem={(alarm) => (
                        <List.Item><Space orientation="vertical">
                            <span><Tag color={alarm.level === 'critical' ? 'red' : 'orange'}>{alarm.level_label}</Tag>{alarm.message} · {alarm.status_label}</span>
                            <Typography.Text type="secondary">{advice[alarm.alarm_code ?? ''] ?? '查看原始告警和最新指标，按设备维护规程排查。'}</Typography.Text>
                            {alarm.handling_note ? <span>处理记录：{alarm.handling_note}</span> : null}
                        </Space></List.Item>
                    )} />
                    <Typography.Title level={5}>指令记录（最近 20 条）</Typography.Title>
                    <List dataSource={data.commands} locale={{ emptyText: '暂无控制记录' }} renderItem={(item) => (
                        <List.Item><Space orientation="vertical">
                            <span>{actions[item.action]} · <Tag>{statuses[item.status]}</Tag> · {businessTime(item.created_at).format('MM-DD HH:mm:ss')}</span>
                            <span>操作人 #{item.requested_by_id} · {item.reason}</span>
                            {item.parameters ? <span>温度 {item.parameters.temperature} ℃ / 转速 {item.parameters.speed} rpm / 压力 {item.parameters.pressure} MPa</span> : null}
                            <span>{item.result_message}</span>
                        </Space></List.Item>
                    )} />
                </Space>
            ) : null}
            <Modal title="操作模拟器" open={editing} onCancel={() => setEditing(false)} onOk={() => form.submit()} confirmLoading={command.isPending}>
                <Form form={form} layout="vertical" initialValues={{ action: 'restart', temperature: 35, speed: 800, pressure: 0.4 }} onFinish={submit}>
                    <Form.Item name="action" label="操作" rules={[{ required: true }]}><Select options={Object.entries(actions).map(([value, label]) => ({ value, label }))} /></Form.Item>
                    {action === 'adjust' ? <>
                        <Form.Item name="temperature" label="温度（20–70 ℃）" rules={[{ required: true }]}><InputNumber min={20} max={70} /></Form.Item>
                        <Form.Item name="speed" label="转速（0–1500 rpm）" rules={[{ required: true }]}><InputNumber min={0} max={1500} precision={0} /></Form.Item>
                        <Form.Item name="pressure" label="压力（0–0.9 MPa）" rules={[{ required: true }]}><InputNumber min={0} max={0.9} step={0.01} /></Form.Item>
                    </> : null}
                    <Form.Item name="reason" label="操作原因" rules={[{ required: true, whitespace: true, message: '请填写操作原因' }]}><Input.TextArea maxLength={500} /></Form.Item>
                </Form>
            </Modal>
        </Drawer>
    );
}
