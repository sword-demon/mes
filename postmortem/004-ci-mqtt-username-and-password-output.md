# PM-004 · CI 测试因空 MQTT 用户名和初始密码输出转义失败

- 日期：2026-12-27
- 模块：后端 CI、设备 MQTT 消费与模拟器控制、`mes:create-admin` 命令
- 状态：已修复并验证
- 关联：[PR #3](https://github.com/sword-demon/mes/pull/3)，修复提交 `7fe1448`，[CI 运行 52115332068](https://github.com/sword-demon/mes/actions/runs/52115332068)

## 现象与影响

在补齐 MQTT 集成测试环境（见 [PM-003](003-mqtt-ci-skips.md)）后，CI 的 `composer ci:check` → `@test` → `@php artisan test` 报告 6 项失败、865 项通过（4917 条断言）。

| 失败测试 | 位置 | 现象 |
| --- | --- | --- |
| 模拟设备重启命令回执 | [EquipmentControlTest.php:85](../tests/Feature/Api/EquipmentControlTest.php#L85) | `ConfigurationInvalidException: The username may not consist of white space only.`，抛出点在 [SimulatorTransport.php:19](../app/Modules/Equipment/Service/SimulatorTransport.php#L19) |
| `mes:create-admin` 自动生成密码 | [CreateAdminCommandTest.php:82](../tests/Feature/CreateAdminCommandTest.php#L82) | `Hash::check($matches[1], $user->password)` 返回 `false` |
| 真实 MQTT 报文消费 | [MqttProtocolTest.php:61](../tests/Feature/MqttProtocolTest.php#L61) | 期望退出码 `0`，实际为 `1` |
| Compose 模拟器五设备遥测 | [MqttProtocolTest.php:90](../tests/Feature/MqttProtocolTest.php#L90) | 期望退出码 `0`，实际为 `1` |
| 终止信号干净退出（SIGTERM） | [MqttProtocolTest.php:114](../tests/Feature/MqttProtocolTest.php#L114) | 子进程始终未输出包含 `已订阅` 的文本 |
| 终止信号干净退出（SIGINT） | [MqttProtocolTest.php:114](../tests/Feature/MqttProtocolTest.php#L114) | 同上 |

影响范围：

- `mes:consume-mqtt` 无法连接 MQTT broker，设备消息采集中断（CI 与任何使用 `.env.example` 默认空凭据的环境均受影响）。
- 设备模拟器远程控制（`SimulatorTransport`）无法发送指令与接收回执。
- `mes:create-admin` 打印的初始密码与入库哈希不一致时，管理员无法用打印的密码登录（真实错误发生频率约 0.5%，仅依赖自动生成密码时触发）。

## 复现与根因

### 1. 空字符串 MQTT 用户名

CI 的 [`Prepare environment`](../.github/workflows/tests.yml) 步骤执行 `cp .env.example .env`，而 [`.env.example`](../.env.example) 中写有 `MQTT_USERNAME=` 与 `MQTT_PASSWORD=`。Laravel 将空环境变量解析为 `""`，修复前 [config/mqtt.php](../config/mqtt.php) 直接透传 `env('MQTT_USERNAME')`，`config('mqtt.username')` 得到 `""` 而非 `null`。

`php-mqtt` 的 `ConnectionSettings` 校验规则是 `getUsername() !== null && trim(getUsername()) === ''` 时抛出 `ConfigurationInvalidException: The username may not consist of white space only.`。因此：

- [SimulatorTransport.php:19](../app/Modules/Equipment/Service/SimulatorTransport.php#L19) 与 [ConsumeMqtt.php:77](../app/Console/Commands/ConsumeMqtt.php#L77) 在 `connect()` 参数校验阶段即失败，`mes:consume-mqtt` 捕获异常后返回 `FAILURE`（退出码 `1`）。
- 信号测试通过 Symfony `Process` 启动子进程，子进程继承了环境中的空 `MQTT_USERNAME`，同样连接失败退出，因此永远不会打印 `已订阅`。

本地日常开发使用的 `.env` 缺少 `MQTT_USERNAME` 行（解析为 `null`），所以修复前本地常规测试通过，只有 CI 与复制 `.env.example` 的环境暴露问题。

最小复现（模拟 CI 的空环境变量）：

```bash
MQTT_USERNAME= php -r 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); var_dump(config("mqtt.username"));'
# 修复前：string(0) ""；修复后：NULL
MQTT_USERNAME= MQTT_PROTOCOL_TESTS=1 php artisan test --filter="stops the host consumer cleanly"
# 修复前：2 failed（第 114 行断言）
```

### 2. 初始密码打印被 Console 格式化破坏

`mes:create-admin` 在未提供 `--password` 时用 `Str::password(20)` 生成密码（[CreateAdmin.php](../app/Console/Commands/CreateAdmin.php)）。其符号池包含 `\`、`<`、`>`。修复前通过 `$this->line("初始密码：{$password}")` 输出，Symfony Console 的 `OutputFormatter` 会把 `\<` 的反斜杠吃掉，并把形如 `<...>` 的片段当作样式标签解析，导致终端/捕获输出中的密码与实际写入数据库哈希的密码不同。

该问题为概率触发：对 200,000 个 `Str::password(20)` 样例实测，有 962 个经 `OutputFormatter` 处理后发生字符变化（约 0.5%），报错示例包括 `\<` 被改写为 `<`。因为测试用正则 `/初始密码：(\S+)/u` 从输出中取密码再校验哈希，只有命中含特殊字符的生成结果时失败。

## 修复经过

| 文件 | 修改 |
| --- | --- |
| [config/mqtt.php:3-12](../config/mqtt.php#L3-L12) | 将空或空白 `MQTT_USERNAME` 归一化为 `null`（先 `trim`），将空 `MQTT_PASSWORD` 归一化为 `null`。所有 MQTT 客户端共用此配置，无需分别修改调用方。 |
| [CreateAdmin.php:16](../app/Console/Commands/CreateAdmin.php#L16)、[CreateAdmin.php:85-86](../app/Console/Commands/CreateAdmin.php#L85-L86) | 打印初始密码前调用 `OutputFormatter::escape($password)`，确保输出文本与入库密码一致。 |

未修改任何测试文件及断言。

## 验证与预防

- 修复后以与 CI 相同的环境（`MQTT_USERNAME= MQTT_PASSWORD= MQTT_PROTOCOL_TESTS=1 MES_SIMULATOR_INTEGRATION=1`）运行 `php artisan test --compact`：871 项通过、4949 条断言、0 失败。
- 单独运行 `MqttProtocolTest|EquipmentControlTest`（含真实 EMQX 与模拟器）：16 项通过；`CreateAdminCommandTest|EquipmentControlTest`：16 项通过。
- `vendor/bin/pint --test` 与 `phpstan analyse` 对改动文件均通过。
- PR #3 的 GitHub Actions `tests` 工作流运行成功（[run 52115332068](https://github.com/sword-demon/mes/actions/runs/52115332068)）。

后续改进项：

- [ ] `config/mqtt.php` 的空值归一化目前只覆盖凭据；若后续新增可选配置项（如客户端证书路径），同样在配置边界处理空字符串，避免下游库抛配置异常。
- [ ] 为 `mes:create-admin` 增加固定包含 `\<`、`>`、`<tag>` 的输出用例，或在测试中注入固定生成器，避免概率性覆盖不足；具体注入方式待确认。
- [ ] 在本地测试前可用 `MQTT_USERNAME= MQTT_PASSWORD= php artisan test` 模拟 `.env.example` 默认凭据，防止仅依赖本地 `.env` 差异而漏检。
- [ ] 评估是否从 [`.env.example`](../.env.example) 移除空值凭据行或保留空行并在 `config/mqtt.php` 归一化；当前保留空行以便使用者填写，由配置层兜底。
