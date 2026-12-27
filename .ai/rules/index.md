# Project Rules

Documented solutions live in `docs/solutions/`, organized by category with YAML frontmatter (`module`, `tags`, `problem_type`); check it when working in documented areas.

修复缺陷前，按症状和模块查阅[问题复盘索引](../../postmortem/README.md)。每次修复后，按索引中的模板新增或更新报告，记录复现证据、根因和回归验证，同步更新索引。

| Globs | Rule |
| --- | --- |
| `database/migrations/**` | [database-migrations.md](database-migrations.md) |
| `frontend/web/src/pages/**/*.tsx` 涉及弹窗表单 | [PM-001：切换记录与取消重开](../../postmortem/001-editor-form-state.md) |
