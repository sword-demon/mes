<?php

namespace App\Modules\Equipment\Service;

use App\Modules\Equipment\Model\Equipment;

/**
 * Translates one equipment's raw run-status values into the five canonical statuses.
 */
final class RunValueMap
{
    /**
     * Raw values accepted when an equipment has no explicit map.
     *
     * @var array<string, string>
     */
    public const array DEFAULT = [
        Equipment::RUNNING => Equipment::RUNNING,
        Equipment::IDLE => Equipment::IDLE,
        Equipment::FAULT => Equipment::FAULT,
        Equipment::REPAIR => Equipment::REPAIR,
        Equipment::OFFLINE => Equipment::OFFLINE,
        'standby' => Equipment::IDLE,
        'maintenance' => Equipment::REPAIR,
    ];

    /**
     * @param  array<int, mixed>|null  $stored
     * @return array<string, string>
     */
    public static function resolve(?array $stored): array
    {
        if ($stored === null || $stored === []) {
            return self::DEFAULT;
        }

        $map = [];

        foreach ($stored as $row) {
            if (! is_array($row) || ! is_string($row['raw'] ?? null) || ! is_string($row['status'] ?? null)) {
                continue;
            }

            $map[$row['raw']] = $row['status'];
        }

        return $map === [] ? self::DEFAULT : $map;
    }

    /**
     * @param  array<int, mixed>|null  $stored
     */
    public static function canonicalize(string $raw, ?array $stored): ?string
    {
        return self::resolve($stored)[$raw] ?? null;
    }
}
