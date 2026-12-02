<?php

namespace App\Modules\Equipment\Service;

use App\Modules\Equipment\Jobs\ProcessEquipmentMessage;
use App\Modules\Equipment\Model\Equipment;
use App\Modules\Equipment\Model\EquipmentMessage;
use Illuminate\Support\Facades\DB;

class EquipmentMessageInbox
{
    public function __construct(
        private readonly EquipmentMessageService $messages,
    ) {}

    public function accept(string $topic, string $payload): EquipmentMessage
    {
        $validated = $this->messages->validate($topic, $payload);
        $receivedAt = now();

        $message = DB::transaction(function () use ($validated, $topic, $payload, $receivedAt): EquipmentMessage {
            $message = EquipmentMessage::query()->firstOrCreate([
                'equipment_id' => $validated['equipment_id'],
                'message_key' => $this->messageKey($topic, $payload, $validated['data']),
            ], [
                'topic' => $topic,
                'payload' => $payload,
                'status' => EquipmentMessage::PENDING,
                'received_at' => $receivedAt,
            ]);

            Equipment::query()->whereKey($validated['equipment_id'])->update([
                'connection_status' => Equipment::CONNECTION_ONLINE,
                'last_seen_at' => $receivedAt,
            ]);

            return $message;
        });

        if ($message->wasRecentlyCreated) {
            ProcessEquipmentMessage::dispatch($message->id, $message->equipment_id);
        }

        return $message;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function messageKey(string $topic, string $payload, array $data): string
    {
        if (isset($data['message_id']) && $data['message_id'] !== '') {
            $id = (string) $data['message_id'];

            return 'id:'.(strlen($id) <= 120 ? $id : hash('sha256', $id));
        }

        return 'sha256:'.hash('sha256', $topic."\n".$payload);
    }
}
