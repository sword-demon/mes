# 38: 质检计划自动建任务

**What to build:** 质检主管按「产品 + 检验类型 + 工序」维护带版本和有效期的质检计划；工序完工与订单完成时自动创建 IPQC/OQC 检验任务，并在任务项上快照标准范围。

**Blocked by:** 18

**Status:** done

- [x] `mes_quality_plans` / `mes_quality_plan_items` 表与计划版本、有效期、启用状态
- [x] 计划作用域 `product_id + inspection_type + process_id`，IPQC 必填工序，OQC 为空
- [x] 有效期重叠时按 `valid_from` 最新解析，接口返回 `overlapping_plans` 供 UI 提示
- [x] 任务项快照 `standard_value / min_value / max_value`，之后改标准不影响已建任务
- [x] `ProcessRecordAwaitingInspection` / `ProductionOrderCompleted` 事件与同步监听器
- [x] 无计划时 IPQC 兜底全部启用项目；计划不可用时工序完工回滚
- [x] OQC 无计划不自动建单，建单失败不阻塞订单完成
- [x] 手工建单复用同一解析逻辑，`source` 区分 plan / fallback / manual
- [x] `quality.plans.*` 权限、API、前端「质检计划」Tab 与任务来源展示
- [x] 演示计划种子数据与 OpenAPI 查询参数
