# PM-002 · SN 页面测试结束后仍有 React 任务访问 window

2026-12-27，在为 [PM-001](001-editor-form-state.md) 接入 Web 测试时发现。影响范围为本地测试进程。

## 现象与影响

首次运行 `composer ci:check` 时，Vitest 报告 42 个文件、164 项测试全部通过，随后报出未捕获的 `ReferenceError: window is not defined`，退出码为 1。后端检查因此没有执行。

## 复现与根因

异常栈指向 React 调度器，Vitest 将异常关联到 SN 管理页测试。该文件通过 `createRoot` 挂载页面，清理时只清空了 `document.body`。React 根节点仍然挂载，调度任务可能在 jsdom 销毁后访问 `window`。这次没有定位到具体是哪一个回调，触发时机也未稳定复现。

## 修复经过

[SN 管理页测试](../frontend/web/src/pages/execution/sn/index.test.tsx) 保存根节点，在每个用例结束时先用 `act` 执行 `root.unmount()`，再清理页面。

## 验证与预防

修改后重跑 `composer ci:check`，Web 阶段 164 项测试通过，进程成功进入后端检查。后续新增手动挂载的组件测试时，给每个 `createRoot` 配对卸载操作。检查整套测试的退出码和未捕获异常，避免只看通过数。

## 2026-12-27 再次出现

[接入 MQTT 的首次 CI](https://github.com/sword-demon/mes/actions/runs/52108580963) 在 164 项 Web 测试通过后报告相同异常，这次指向生产任务页。此前只处理了 SN 页，遗漏了其他直接调用 `createRoot(container).render(...)` 的测试。为生产任务、订单、派工、报工、物料、产品和 `Can` 组件测试补齐卸载。验证时覆盖这 7 个文件，并重跑完整工作流，确认后端测试也执行完毕。
