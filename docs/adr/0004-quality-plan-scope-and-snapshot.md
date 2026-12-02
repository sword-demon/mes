# 质检计划按产品、检验类型和工序匹配

质检计划使用 `product_id + inspection_type + process_id` 作为作用域，IPQC 绑定工序，OQC 的工序为空。它只选择现有 `InspectionItem`，不复制一套检验特性；任务创建时把有效 `InspectionStandard` 快照到任务项，避免计划或标准随后变化导致判定漂移。手工建单和自动建单共用同一套计划解析逻辑。

**Consequences**: 工艺路线换版本不会让计划失效；同一检验项在不同产品/工序上暂时不能配置不同上下限，后续通过计划项覆盖值扩展。
