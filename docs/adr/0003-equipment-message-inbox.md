# 设备消息先落收件箱再异步处理

MQTT QoS1 的 PUBACK 在回调前发出，回调内直接写库一旦失败就会丢消息。所有设备消息先以 `topic + 原始 payload` 的确定性哈希幂等写入 `mes_equipment_messages`，再由队列任务解析为 `mes_equipment_data`；失败可重试、可重放，收件箱保留期独立于业务样本。

**Consequences**: 设备样本的落库变为最终一致；看门狗以服务端接收时间为准，而不是处理完成时间；需要新增独立的设备消息队列与 worker。
