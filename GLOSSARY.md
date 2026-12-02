# mes

制造执行系统，覆盖生产订单、任务、工序流转、质量、物料与设备追溯。

## Language

**生产订单 (Production Order)**:
一张按产品、BOM、工艺路线和产线组织生产的历史单据；它固定版本快照，并拥有从草稿到关闭的状态。
_Avoid_: 工单, 生产工单

**订单状态 (Order Status)**:
生产订单在生命周期中的当前阶段；合法迁移由订单状态机决定。
_Avoid_: 订单阶段, 订单进度

**订单动作 (Order Action)**:
改变生产订单状态的命名业务动作，例如提交、审核、下达、开工、暂停、恢复、完成、关闭、取消；编辑不属于订单动作。
_Avoid_: 按钮, 操作

**可编辑订单 (Editable Order)**:
订单处于 `draft` 时，允许修改订单内容；编辑不是一次状态迁移。
_Avoid_: 草稿订单, 可修改订单

**可拆分订单 (Splittable Order)**:
订单处于 `released` 时，允许拆分为生产任务。
_Avoid_: 可下达订单, 可排产订单

**可报工状态 (Reportable Order Status)**:
订单处于 `released`、`in_progress` 或 `paused` 时，允许对订单下的任务报工；任务自身是否可报工是任务级事实。
_Avoid_: 可生产订单, 执行中订单

**可生成 SN 状态 (Serial-Number-Generatable Order Status)**:
订单处于 `released`、`in_progress` 或 `paused` 时，允许生成产品 SN。
_Avoid_: 可打印订单, 可追溯订单

**可领料状态 (Requisitionable Order Status)**:
订单处于 `released`、`in_progress` 或 `paused` 时，允许创建领料单。
_Avoid_: 可发料订单, 可投料订单

**可统计订单 (Countable Order)**:
未被取消的生产订单；它进入生产统计口径，不代表订单已经开工或完成。
_Avoid_: 有效订单, 统计有效订单

**允许的动作 (Allowed Actions)**:
当前订单状态下领域允许执行的动作集合；用户是否能执行还要再经过权限判断。
_Avoid_: 可用按钮, 操作权限

**订单完成 (Order Completion)**:
订单从 `in_progress` 进入 `completed` 的状态迁移；当前不要求任务、工序或报工全部收口。
_Avoid_: 订单结案, 生产结束

**订单关闭 (Order Closure)**:
订单从 `completed` 进入 `closed` 的终态迁移；当前不再检查其他业务对象。
_Avoid_: 订单归档, 订单结束

### 设备

**设备消息 (Equipment Message)**:
设备经 MQTT 上报的一条原始报文，尚未解析为业务样本。
_Avoid_: 设备数据, 采集数据

**收件箱 (Inbox)**:
暂存已通过校验、等待异步处理的设备消息的地方；它不是设备历史。
_Avoid_: 消息队列, 设备缓存

**设备样本 (Equipment Sample)**:
从设备消息解析出的状态、数据或告警记录，进入设备历史。
_Avoid_: 设备消息, 原始数据

**采集器 (Collector)**:
持续连接 MQTT Broker、接收设备消息并写入收件箱的进程；它不解析业务样本。
_Avoid_: 消费者, MQTT 客户端

**连接状态 (Connection Status)**:
服务端观察到的设备可达性，表示最近是否仍在接收该设备的消息；与设备上报的运行状态无关。
_Avoid_: 在线状态, 离线状态

**运行状态 (Run Status)**:
设备上报的当前运行情况，例如运行、待机、故障、维修、离线；不代表服务端是否还能收到消息。
_Avoid_: 设备状态（单独使用时）

**失联 (Silent)**:
已上报过的设备超过约定心跳窗口没有新消息的状态；它是连接状态的一种，不是设备上报的离线。
_Avoid_: 离线（指设备上报的 `offline`）

### 质量

**质检计划 (Quality Plan)**:
按产品、检验类型和工序定义“适用哪些检验项目、在什么时间生效”的配置；它决定建检验任务时使用哪组检验项目。
_Avoid_: 检验标准, 检验任务

**检验项目 (Inspection Item)**:
被检验的特性，例如温度、转速、外观；它拥有一个全局检验标准。
_Avoid_: 质检计划, 检验任务

**检验标准 (Inspection Standard)**:
检验项目允许的取值范围（标准值与上下限）；任务创建时会把当前有效标准快照到任务项。
_Avoid_: 质检计划, 检验结果

**检验任务 (Inspection Task)**:
针对某个生产订单或工序检验轮次的一次检验执行，分为 IPQC 过程检验和 OQC 出货检验；可由质检计划自动创建，也可手工创建。
_Avoid_: 质检计划, 检验记录

**计划生效 (Plan Effective)**:
质检计划在业务日期落入有效期且处于启用状态；同范围重叠时，最近 `valid_from` 的计划优先。
_Avoid_: 计划启用, 计划可用

**计划版本 (Plan Version)**:
同一产品、检验类型和工序下用于区分质检计划内容的可读标识；同作用域内版本号唯一。
_Avoid_: 计划编号, 计划修订号

**任务来源 (Task Source)**:
检验任务由哪条路径产生：计划（`plan`）、无计划兜底（`fallback`）或人工创建（`manual`）。
_Avoid_: 任务类型, 检验来源

**兜底检验 (Fallback Inspection)**:
产品/工序没有生效质检计划时，IPQC 使用全部启用检验项目建任务；它不是一条正式计划。
_Avoid_: 默认计划, 临时计划
