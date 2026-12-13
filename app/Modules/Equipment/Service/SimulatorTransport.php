<?php

namespace App\Modules\Equipment\Service;

use App\Modules\Equipment\Model\EquipmentCommand;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;

class SimulatorTransport
{
    /** @return array{status: string, message: string} */
    public function execute(EquipmentCommand $command, string $device): array
    {
        $client = new MqttClient(config('mqtt.host'), (int) config('mqtt.port'), 'mes-control-'.$command->request_id, MqttClient::MQTT_3_1_1);
        $result = null;
        $topic = 'mes/'.config('mqtt.factory').'/'.$device;
        try {
            $client->connect((new ConnectionSettings)
                ->setUsername(config('mqtt.username'))->setPassword(config('mqtt.password'))
                ->setConnectTimeout(3)->setSocketTimeout(2)->setKeepAliveInterval(30), true);
            $client->subscribe($topic.'/command-result', function (string $topic, string $message, bool $retained) use ($command, $device, &$result): void {
                $data = json_decode($message, true);
                if ($retained || ! is_array($data) || ($data['request_id'] ?? null) !== $command->request_id
                    || ($data['device_code'] ?? null) !== $device
                    || ! in_array($data['status'] ?? null, ['succeeded', 'failed'], true)
                    || ! is_string($data['message'] ?? null)) {
                    return;
                }
                $result = ['status' => $data['status'], 'message' => mb_substr($data['message'], 0, 1000)];
            }, 1);
            $started = microtime(true);
            $deadline = $started + 8;
            $sent = false;
            while (microtime(true) < $deadline && $result === null) {
                $client->loopOnce($started, true);
                if (! $sent) {
                    // SUBSCRIBE precedes PUBLISH on the same ordered connection.
                    $client->publish($topic.'/command', json_encode([
                        'request_id' => $command->request_id, 'device_code' => $device,
                        'action' => $command->action, 'parameters' => $command->parameters ?? (object) [],
                        'expires_at' => $command->expires_at->toISOString(),
                    ], JSON_THROW_ON_ERROR), 1, false);
                    $sent = true;
                }
            }

            return $result ?? ['status' => 'timeout', 'message' => '未收到模拟器回执，执行结果未知，请查看最新采集数据后再操作'];
        } finally {
            if ($client->isConnected()) {
                $client->disconnect();
            }
        }
    }
}
