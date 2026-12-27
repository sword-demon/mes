# PM-001 · 编辑第二条记录时，弹窗仍显示第一条的数据

- 日期：2026-12-27
- 模块：Web 管理端，React 与 Ant Design 表单
- 状态：已修复并部署

## 现象与影响

在用户管理中编辑“操作工”，关闭弹窗，再点“质检员”的编辑按钮。弹窗中的姓名仍是“操作工”。保存逻辑从当前选中的记录取 ID，字段值却来自旧表单。此时点击保存，可能把第一条记录的内容写到第二条。现有证据确认了显示错误，实际误写次数未知。

| 复现操作 | 修复前 | 预期 |
| --- | --- | --- |
| 编辑有手机号的用户，再编辑手机号为空的用户 | 仍显示前一位用户的信息 | 显示当前用户，手机号为空 |
| 切换启用开关，取消后立即重开同一用户 | 未保存的开关值仍在 | 恢复已保存的状态 |
| 关闭工厂 FAC01，再编辑 FAC02 | 编码显示 FAC01 | 编码显示 FAC02，保存请求指向第二家工厂 |
| 编辑 BOM-P001-01，关闭后点新增 | 编码仍为 BOM-P001-01 | 编码和版本为空 |

## 根因

页面在弹窗外调用 `Form.useForm()`，把同一个实例交给不同记录。切换记录时，React 根据 `Form` 的 `key` 重建了表单组件，父页面持有的实例仍保留旧值。新的 `initialValues` 无法覆盖这份状态。

只在关闭动画结束后销毁弹窗也有时间差。用户立即重开同一条记录时，原实例可能仍在。BOM 还同时使用了手动回填和初始化值，编辑后调用 `resetFields()` 会恢复上一次编辑的默认值。

原有测试主要检查列表、按钮权限和单次操作，缺少在同一页面连续打开两条不同记录的步骤。原 CI 只对 Web 执行类型检查，也无法捕捉这种运行时错误。

## 修复经过

| 时间（北京时间） | 修复 |
| --- | --- |
| 19:43 · [8b59571](https://github.com/sword-demon/mes/commit/8b59571ce2db10dfed654b4bed4ad4687b46e00f) | [用户管理](../frontend/web/src/pages/system/users/index.tsx) 按记录 ID、创建模式和关闭状态切换弹窗的 `key`。表单自行持有状态，确定按钮通过 `form` 属性提交当前表单。 |
| 19:49 · [544ad11](https://github.com/sword-demon/mes/commit/544ad112742c46bb5fa6bac156ff9793f1fc5c70) | 同步修复角色、菜单、部门、BOM 及子项、工艺路线及工序、工序异常与返工原因。移除 BOM 重复回填逻辑。 |

[公共编辑组件](../frontend/web/src/pages/basic-data/resource-page.tsx) 一处修复覆盖工厂、车间、产线、班组、员工、产品、物料、工序、检验项目和缺陷代码。组件用 `useId()` 区分同一页面上不同表单的提交目标。

## 验证与预防

在仓库根目录运行以下命令，复查最初失败的三个场景。

```bash
npm --prefix frontend/web test -- src/pages/system/users src/pages/basic-data/factories src/pages/basic-data/boms
```

- [用户管理测试](../frontend/web/src/pages/system/users/index.test.tsx) 覆盖切换用户、取消重开、转新增和保存目标 ID。
- [工厂测试](../frontend/web/src/pages/basic-data/factories/index.test.tsx) 同时检查空联系人、停用状态、请求 URL 和提交内容。
- [BOM 测试](../frontend/web/src/pages/basic-data/boms/index.test.tsx) 检查从编辑转新增时编码和版本均已清空。

修复时 Web 全量测试 164 项通过，生产构建成功。Chrome 使用线上记录验证了用户、角色、菜单、部门、车间、产线、班组和员工。BOM、工艺路线及其子项和工序流转使用浏览器模拟数据验证。线上操作均取消编辑，写入目标由自动化测试验证。

以后修改弹窗时，用两条字段差异明显的记录连续操作，至少包含一个空字段和一个相反的开关值。再测取消后立即重开、编辑转新增。提交测试同时断言目标 ID 和请求体，防止界面正确但写错记录。

复盘后将 Web 测试加入 [`composer ci:check`](../composer.json)，由 [GitHub Actions](../.github/workflows/tests.yml) 在 PR 和推送到 `main` 时执行。
