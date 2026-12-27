# PM-003 · CI 成功时有 5 项 MQTT 集成测试被跳过

2026-12-27，在核对 [GitHub Actions 的测试汇总](https://github.com/sword-demon/mes/actions/runs/52107399014) 时发现。Pest 报告 866 项通过、5 项跳过，流水线返回成功。

## 现象与根因

这 5 项测试依赖真实 MQTT 通信。原工作流只准备了 PHP、Node 和项目依赖，缺少 EMQX、设备模拟器和两个显式开关。默认跳过允许开发者在没有运行 Docker 服务时执行常规测试，也使 CI 的成功状态掩盖了这一覆盖缺口。

| 开关 | 受影响的测试 |
| --- | --- |
| `MQTT_PROTOCOL_TESTS=1` | [真实报文消费、五台设备遥测、SIGTERM 退出、SIGINT 退出](../tests/Feature/MqttProtocolTest.php) |
| `MES_SIMULATOR_INTEGRATION=1` | [模拟设备重启命令回执](../tests/Feature/Api/EquipmentControlTest.php) |

## 修复与验证

[CI 工作流](../.github/workflows/tests.yml) 通过现有 Compose 启动模拟器及其依赖 EMQX。模拟器等待 EMQX 健康后启动，CI 将上报间隔缩短至 1 秒，并在运行检查时启用两个开关。

本地对照运行上述两个测试文件和队列测试。默认环境下 20 项通过、5 项跳过。启用真实服务后，25 项全部通过，断言数从 78 增至 114。队列超时测试依赖的 `pcntl` 已可用。

在本机默认测试端口空闲时，从仓库根目录执行以下命令。使用独立 Compose 项目，避免给日常开发中的模拟器发送重启指令。

```bash
MQTT_INTERVAL=1 docker compose --env-file /dev/null -p mes-ci-check -f docker/docker-compose.yml up --build --wait --wait-timeout 120 simulator
MQTT_HOST=127.0.0.1 MQTT_PORT=11883 MQTT_PROTOCOL_TESTS=1 MES_SIMULATOR_INTEGRATION=1 vendor/bin/pest --fail-on-skipped tests/Feature/MqttProtocolTest.php tests/Feature/Api/EquipmentControlTest.php tests/Feature/QueueTest.php
docker compose --env-file /dev/null -p mes-ci-check -f docker/docker-compose.yml down -v
```

## 后续检查

新增带条件跳过的集成测试时，同时检查 CI 是否提供依赖服务并满足开关条件。验收时核对 Pest 的通过数、跳过数和断言数。
