<?php

return [
    'simulator_control_enabled' => (bool) env('EQUIPMENT_SIMULATOR_CONTROL_ENABLED', false),
    'simulator_devices' => array_values(array_filter(array_map('trim', explode(',', (string) env('MQTT_DEVICES', 'EQ-SMT-01,EQ-REFLOW-01,EQ-CNC-01,EQ-ASM-01,EQ-TEST-01'))))),

    'data_retention_days' => (int) env('EQUIPMENT_DATA_RETENTION_DAYS', 31),

    'silence_timeout_seconds' => (int) env('EQUIPMENT_SILENCE_TIMEOUT_SECONDS', 300),

    'collector_stale_seconds' => (int) env('EQUIPMENT_COLLECTOR_STALE_SECONDS', 60),

    'collector_heartbeat_key' => 'mes:equipment:collector-heartbeat',

    'message_pending_requeue_seconds' => (int) env('EQUIPMENT_MESSAGE_PENDING_REQUEUE_SECONDS', 300),

    'message_processing_requeue_seconds' => (int) env('EQUIPMENT_MESSAGE_PROCESSING_REQUEUE_SECONDS', 600),

    'message_processed_retention_days' => (int) env('EQUIPMENT_MESSAGE_PROCESSED_RETENTION_DAYS', 7),

    'message_failed_retention_days' => (int) env('EQUIPMENT_MESSAGE_FAILED_RETENTION_DAYS', 30),
];
