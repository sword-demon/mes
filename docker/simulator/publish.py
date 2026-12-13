"""Publish simulated MES device telemetry to EMQX.

Topics follow `mes/{factory}/{device}/status|data|alarm`. Devices cycle through
running / standby / fault / maintenance / offline. Output only grows while a
device is running, so maintenance and offline devices never inflate production.
"""

import json
import os
import random
import signal
import math
from collections import OrderedDict
from queue import Queue, Empty, Full
import time
from datetime import datetime, timezone

import paho.mqtt.client as mqtt

HOST = os.getenv("MQTT_HOST", "emqx")
PORT = int(os.getenv("MQTT_PORT", "1883"))
FACTORY = os.getenv("MQTT_FACTORY", "F001")
DEVICES = [d.strip() for d in os.getenv("MQTT_DEVICES", "").split(",") if d.strip()]
INTERVAL = float(os.getenv("MQTT_INTERVAL", "5"))
USERNAME = os.getenv("MQTT_USERNAME", "")
PASSWORD = os.getenv("MQTT_PASSWORD", "")

RUNNING = "running"
STANDBY = "standby"
FAULT = "fault"
MAINTENANCE = "maintenance"
OFFLINE = "offline"

PRODUCTIVE_STATES = {RUNNING}

# status -> [(next status, weight)]
TRANSITIONS = {
    RUNNING: [(RUNNING, 90), (STANDBY, 6), (FAULT, 2), (OFFLINE, 2)],
    STANDBY: [(RUNNING, 60), (STANDBY, 30), (MAINTENANCE, 10)],
    FAULT: [(MAINTENANCE, 70), (FAULT, 30)],
    MAINTENANCE: [(STANDBY, 70), (MAINTENANCE, 30)],
    OFFLINE: [(STANDBY, 80), (OFFLINE, 20)],
}

ALARM_MESSAGES = {
    "over_temperature": "温度超限",
    "over_speed": "转速超限",
    "over_pressure": "压力超限",
    "device_fault": "设备故障",
}

# 量程与分级告警阈值集中在一处，与 Laravel 侧保持同一口径。
TEMPERATURE_RANGE = (35.0, 70.0)
SPEED_RANGE = (800, 1500)
PRESSURE_RANGE = (0.4, 0.9)

THRESHOLDS = {
    "over_temperature": {"info": 60.0, "warning": 64.0, "critical": 68.0},
    "over_speed": {"info": 1200, "warning": 1350, "critical": 1450},
    "over_pressure": {"info": 0.70, "warning": 0.80, "critical": 0.85},
}

ALARM_METRICS = {
    "over_temperature": "temperature",
    "over_speed": "speed",
    "over_pressure": "pressure",
}

LEVEL_RANKS = {"info": 1, "warning": 2, "critical": 3}

stop = False
commands = Queue(maxsize=100)


def detect_alarm(payload, current):
    best = None

    for alarm_code, metric in ALARM_METRICS.items():
        measured = payload[metric]
        level = next(
            (
                candidate
                for candidate in ("critical", "warning", "info")
                if measured > THRESHOLDS[alarm_code][candidate]
            ),
            None,
        )

        if level is not None and (best is None or LEVEL_RANKS[level] > LEVEL_RANKS[best[1]]):
            best = (alarm_code, level)

    if best is not None:
        return best

    if current == FAULT:
        return "device_fault", "critical"

    return None, None


def handle_stop(signum, frame):
    global stop
    stop = True


def now():
    return datetime.now(timezone.utc).isoformat()


def pick_state(current):
    choices = TRANSITIONS[current]
    return random.choices(
        [state for state, _ in choices],
        weights=[weight for _, weight in choices],
    )[0]


def topic(device, kind):
    return f"mes/{FACTORY}/{device}/{kind}"


def publish(client, destination, payload):
    message = client.publish(destination, payload, qos=1)

    if message.rc != mqtt.MQTT_ERR_SUCCESS:
        raise RuntimeError(f"MQTT publish failed: {message.rc}")

    message.wait_for_publish(timeout=5)

    if not message.is_published():
        raise RuntimeError("MQTT acknowledgement timed out")


def receive_command(client, userdata, message):
    if message.retain or len(message.payload) > 4096:
        return
    parts = message.topic.split("/")
    if len(parts) != 4 or parts[:2] != ["mes", FACTORY] or parts[2] not in DEVICES or parts[3] != "command":
        return
    try:
        payload = json.loads(message.payload)
        if not isinstance(payload, dict) or payload.get("device_code") != parts[2]:
            return
        commands.put_nowait(payload)
    except (ValueError, UnicodeDecodeError, Full):
        return


def apply_command(command, states, settings, held_until, results):
    device = command.get("device_code")
    request_id = command.get("request_id")
    if device not in states or not isinstance(request_id, str) or len(request_id) > 64:
        return None
    key = (device, request_id)
    if key in results:
        return results[key]
    result = {"request_id": request_id, "device_code": device, "status": "failed", "message": "不支持的模拟器指令"}
    try:
        expiry = datetime.fromisoformat(command["expires_at"].replace("Z", "+00:00"))
        if expiry <= datetime.now(timezone.utc):
            result["message"] = "指令已过期，未执行"
        elif command.get("action") in ("restart", "recover", "fault", "adjust"):
            action = command["action"]
            if action == "adjust":
                params = command.get("parameters")
                limits = {"temperature": (20, 70), "speed": (0, 1500), "pressure": (0, 0.9)}
                if not isinstance(params, dict) or set(params) != set(limits) or any(
                    isinstance(params[k], bool) or not isinstance(params[k], (int, float))
                    or not math.isfinite(params[k]) or not low <= params[k] <= high
                    for k, (low, high) in limits.items()
                ) or int(params["speed"]) != params["speed"]:
                    raise ValueError("invalid parameters")
                settings[device] = dict(params)
                states[device] = RUNNING
                result["message"] = "模拟运行参数已应用"
            elif action == "fault":
                states[device] = FAULT
                settings.pop(device, None)
                result["message"] = "模拟故障已注入，可执行故障恢复验证"
            else:
                states[device] = STANDBY if action == "restart" else RUNNING
                settings[device] = {"temperature": 35.0, "speed": 800, "pressure": 0.4}
                result["message"] = "模拟设备已重启至待机，累计产量保留" if action == "restart" else "模拟故障已恢复，运行参数已重置为正常值"
            held_until[device] = time.monotonic() + 60
            result["status"] = "succeeded"
    except (KeyError, ValueError, TypeError, OverflowError):
        result["message"] = "指令格式或参数无效，未执行"
    results[key] = result
    if len(results) > 1000:
        results.popitem(last=False)
    return result


def main():
    if not DEVICES:
        raise SystemExit("MQTT_DEVICES is empty")

    signal.signal(signal.SIGTERM, handle_stop)
    signal.signal(signal.SIGINT, handle_stop)

    client = mqtt.Client(mqtt.CallbackAPIVersion.VERSION2, client_id="mes-simulator")

    if USERNAME:
        client.username_pw_set(USERNAME, PASSWORD or None)

    connected = False

    def on_connect(client, userdata, flags, reason_code, properties):
        nonlocal connected

        if reason_code.is_failure:
            raise RuntimeError("MQTT connection rejected")

        connected = True
        for device in DEVICES:
            client.subscribe(topic(device, "command"), qos=1)

    client.on_message = receive_command
    client.on_connect = on_connect
    client.connect(HOST, PORT, keepalive=30)
    deadline = time.monotonic() + 5

    while not connected:
        if stop:
            client.disconnect()
            return

        if time.monotonic() >= deadline:
            raise RuntimeError("MQTT connection acknowledgement timed out")

        if client.loop(timeout=1) != mqtt.MQTT_ERR_SUCCESS:
            raise RuntimeError("MQTT connection failed")

    client.loop_start()

    try:
        simulate(client)
    finally:
        client.disconnect()
        client.loop_stop()


def simulate(client):
    states = {device: RUNNING for device in DEVICES}
    settings = {}
    held_until = {}
    results = OrderedDict()
    output = {device: 0 for device in DEVICES}
    runtime = {device: 0.0 for device in DEVICES}
    sampled_at = {device: time.monotonic() for device in DEVICES}

    # 先发一次初始状态，消费者才有基线，不必等第一次状态跃迁。
    for device in DEVICES:
        initial = {
            "device_code": device,
            "timestamp": now(),
            "status": states[device],
            "temperature": 35.0,
            "speed": 800,
            "pressure": 0.4,
            "output": output[device],
            "runtime_seconds": 0,
        }
        publish(
            client,
            topic(device, "status"),
            json.dumps(initial, ensure_ascii=False),
        )

    while not stop:
        acknowledgements = []
        while True:
            try:
                command = commands.get_nowait()
            except Empty:
                break
            result = apply_command(command, states, settings, held_until, results)
            if result is not None:
                acknowledgements.append(result)
        for device in DEVICES:
            previous = states[device]
            sampled_now = time.monotonic()

            if previous == RUNNING:
                runtime[device] += sampled_now - sampled_at[device]

            sampled_at[device] = sampled_now
            current = previous if time.monotonic() < held_until.get(device, 0) else pick_state(previous)
            states[device] = current

            timestamp = now()

            running = current in PRODUCTIVE_STATES
            temperature = round(random.uniform(*TEMPERATURE_RANGE), 1) if running else round(random.uniform(20.0, 40.0), 1)
            speed = random.randint(*SPEED_RANGE) if running else 0
            pressure = round(random.uniform(*PRESSURE_RANGE), 2) if running else 0.0

            if running and device in settings and time.monotonic() < held_until.get(device, 0):
                temperature = settings[device]["temperature"]
                speed = int(settings[device]["speed"])
                pressure = settings[device]["pressure"]

            if running:
                output[device] += random.randint(1, 5)

            payload = {
                "device_code": device,
                "timestamp": timestamp,
                "status": current,
                "temperature": temperature,
                "speed": speed,
                "pressure": pressure,
                "output": output[device],
                "runtime_seconds": int(runtime[device]),
            }

            if current != previous:
                publish(
                    client,
                    topic(device, "status"),
                    json.dumps(payload, ensure_ascii=False),
                )

            publish(
                client,
                topic(device, "data"),
                json.dumps(payload, ensure_ascii=False),
            )

            alarm, level = detect_alarm(payload, current)

            if alarm:
                publish(
                    client,
                    topic(device, "alarm"),
                    json.dumps(
                        {
                            **payload,
                            "alarm_code": alarm,
                            "message": ALARM_MESSAGES[alarm],
                            "level": level,
                        },
                        ensure_ascii=False,
                    ),
                )

        # Publish the resulting telemetry before acknowledging the command.
        for result in acknowledgements:
            publish(client, topic(result["device_code"], "command-result"), json.dumps(result, ensure_ascii=False))
        time.sleep(INTERVAL)


if __name__ == "__main__":
    main()
