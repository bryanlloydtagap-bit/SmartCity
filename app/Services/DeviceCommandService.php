<?php

namespace App\Services;

use App\Services\Contracts\StateStore;
use App\Services\Storage\DatabaseStateStore;

/**
 * Device command outbox service.
 *
 * Manages the server->device command queue with delivery/ack lifecycle.
 * Devices poll for commands or receive them piggybacked on telemetry responses.
 */
final class DeviceCommandService
{
    private StateStore $store;

    public function __construct(?StateStore $store = null)
    {
        $this->store = $store ?? new DatabaseStateStore();
    }

    /**
     * Enqueue a command for a device.
     *
     * @param array{action: string, payload?: array, expires_seconds?: int} $options
     * @return array{ok: bool, command_id?: string, error?: string}
     */
    public function enqueueCommand(string $deviceId, string $module, array $options): array
    {
        $action = trim((string) ($options['action'] ?? ''));
        $payload = $options['payload'] ?? [];
        $expiresSeconds = (int) ($options['expires_seconds'] ?? 60);

        if ($action === '') {
            return ['ok' => false, 'error' => 'Action is required.'];
        }

        // Validate device exists and is active
        $state = $this->store->read();
        $device = $state['devices'][$deviceId] ?? null;
        if ($device === null || ! $device['active']) {
            return ['ok' => false, 'error' => 'Device not found or inactive.'];
        }
        if (($device['module'] ?? null) !== $module) {
            return ['ok' => false, 'error' => 'Device is not bound to this module.'];
        }

        $commandId = bin2hex(random_bytes(20));
        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', strtotime("+{$expiresSeconds} seconds"));

        $command = [
            'id' => $commandId,
            'device_id' => $deviceId,
            'module' => $module,
            'action' => $action,
            'payload' => $payload !== [] ? json_encode($payload) : null,
            'status' => 'pending',
            'created_at' => $now,
            'delivered_at' => null,
            'acked_at' => null,
            'expires_at' => $expiresAt,
            'result' => null,
        ];

        $result = $this->store->transact(static function (array &$state) use ($command): bool {
            $state['device_commands'] ??= [];
            $state['device_commands'][$command['id']] = $command;
            self::pruneFinalizedCommands($state);
            return true;
        });

        if (! $result) {
            return ['ok' => false, 'error' => 'Failed to persist command.'];
        }

        return ['ok' => true, 'command_id' => $commandId];
    }

    /**
     * Get pending commands for a device (used by device poll endpoint).
     *
     * @return array<int, array>
     */
    public function getPendingCommandsForDevice(string $deviceId): array
    {
        $state = $this->store->read();
        $commands = $state['device_commands'] ?? [];

        $result = [];
        $now = new \DateTime();
        foreach ($commands as $cmd) {
            if ($cmd['device_id'] !== $deviceId) {
                continue;
            }
            if ($cmd['status'] !== 'pending') {
                continue;
            }
            if (isset($cmd['expires_at']) && $cmd['expires_at'] !== null) {
                $expires = new \DateTime($cmd['expires_at']);
                if ($expires < $now) {
                    continue;
                }
            }
            $result[] = $cmd;
        }

        return array_values($result);
    }

    /**
     * Process command acknowledgment from a device.
     *
     * @param array{id: string, module: string} $device
     * @param array{id: string, status: string, result?: mixed} $ack
     *
     * @return array{ok: bool, error?: string}
     */
    public function acknowledgeCommand(array $device, array $ack): array
    {
        $commandId = (string) ($ack['id'] ?? '');
        $status = (string) ($ack['status'] ?? '');
        $result = $ack['result'] ?? null;

        if ($commandId === '' || ! in_array($status, ['acked', 'failed'], true)) {
            return ['ok' => false, 'error' => 'Invalid ack payload.'];
        }

        return $this->store->transact(static function (array &$state) use ($device, $commandId, $status, $result): array {
            $commands = $state['device_commands'] ?? [];
            if (! isset($commands[$commandId])) {
                return ['ok' => false, 'error' => 'Command not found.'];
            }

            $cmd = $commands[$commandId];
            if ($cmd['device_id'] !== $device['id']) {
                return ['ok' => false, 'error' => 'Command does not belong to this device.'];
            }
            if ($cmd['status'] !== 'pending' && $cmd['status'] !== 'delivered') {
                return ['ok' => false, 'error' => 'Command already finalized.'];
            }

            $now = date('Y-m-d H:i:s');
            $cmd['status'] = $status;
            $cmd['acked_at'] = $now;
            if ($result !== null) {
                $cmd['result'] = is_array($result) || is_object($result) ? json_encode($result) : (string) $result;
            }

            // Apply physical effect on ack
            if ($status === 'acked') {
                self::applyCommandEffectStatic($state, $cmd);
            } elseif ($status === 'failed') {
                $notificationMsg = "Device {$device['name']} reported command failure: {$cmd['action']}";
                \App\Services\StateEvents::notify($state, $cmd['module'], $notificationMsg, 'danger');
                \App\Services\StateEvents::activity($state, "Command failed: {$cmd['action']} for {$device['name']}", $cmd['module']);
            }

            $state['device_commands'][$commandId] = $cmd;
            self::pruneFinalizedCommands($state);

            return ['ok' => true];
        });
    }

    /**
     * Sweep expired commands (called periodically).
     */
    public function sweepExpired(): array
    {
        return $this->store->transact(static function (array &$state): array {
            $commands = $state['device_commands'] ?? [];
            $now = new \DateTime();
            $expiredCount = 0;

            foreach ($commands as $id => $cmd) {
                if ($cmd['status'] !== 'pending' && $cmd['status'] !== 'delivered') {
                    continue;
                }
                if (! isset($cmd['expires_at']) || $cmd['expires_at'] === null) {
                    continue;
                }
                $expires = new \DateTime($cmd['expires_at']);
                if ($expires < $now) {
                    $commands[$id]['status'] = 'expired';
                    $expiredCount++;

                    \App\Services\StateEvents::notify($state, $cmd['module'], "Command {$cmd['action']} for device {$cmd['device_id']} expired without ack.", 'warning');
                    \App\Services\StateEvents::activity($state, "Command expired: {$cmd['action']} for device {$cmd['device_id']}", $cmd['module']);
                }
            }

            $state['device_commands'] = $commands;
            self::pruneFinalizedCommands($state);

            return ['ok' => true, 'expired' => $expiredCount];
        });
    }

    /**
     * Prune finalized command history per device, keeping the newest $keepPerDevice
     * finalized (acked/failed/expired) commands and all pending/delivered commands.
     * Runs silently and never emits notifications.
     */
    public static function pruneFinalizedCommands(array &$state, int $keepPerDevice = 200): int
    {
        $commands = $state['device_commands'] ?? [];
        if (! is_array($commands) || $commands === []) {
            return 0;
        }

        $finalizedStatuses = ['acked', 'failed', 'expired'];
        $kept = [];
        $finalizedByDevice = [];

        foreach ($commands as $id => $cmd) {
            if (! is_array($cmd)) {
                continue;
            }
            $commandId = (string) ($cmd['id'] ?? $id);
            if (in_array($cmd['status'] ?? '', $finalizedStatuses, true)) {
                $finalizedByDevice[(string) ($cmd['device_id'] ?? '')][] = $cmd + ['id' => $commandId];
            } else {
                $kept[$commandId] = $cmd + ['id' => $commandId];
            }
        }

        $removed = 0;
        $keepPerDevice = max(0, $keepPerDevice);
        foreach ($finalizedByDevice as $list) {
            usort($list, static function (array $a, array $b): int {
                $time = strtotime((string) ($b['created_at'] ?? '')) <=> strtotime((string) ($a['created_at'] ?? ''));
                if ($time !== 0) {
                    return $time;
                }
                return strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
            });

            $keep = array_slice($list, 0, $keepPerDevice);
            $removed += count($list) - count($keep);
            foreach ($keep as $cmd) {
                $kept[(string) $cmd['id']] = $cmd;
            }
        }

        $state['device_commands'] = $kept;

        return $removed;
    }

    /**
     * Get command history for a device (admin UI).
     *
     * @return array<int, array>
     */
    public function getCommandHistory(string $deviceId, int $limit = 50): array
    {
        $state = $this->store->read();
        $commands = $state['device_commands'] ?? [];

        $result = [];
        foreach ($commands as $cmd) {
            if ($cmd['device_id'] !== $deviceId) {
                continue;
            }
            $result[] = $cmd;
        }

        usort($result, static fn (array $a, array $b): int => strtotime($b['created_at']) <=> strtotime($a['created_at']));

        return array_slice($result, 0, $limit);
    }

    /**
     * Get readings for a device (admin UI) - downsampled.
     *
     * @return array<int, array>
     */
    public function getDeviceReadings(string $deviceId, ?string $from, ?string $to, ?string $metric, int $limit = 200): array
    {
        $conn = $this->store->connection();
        if ($conn === null) {
            // No database connection available (e.g., in-memory test store)
            return [];
        }

        $where = ['device_id = ?'];
        $params = [$deviceId];
        $types = 's';

        if ($from !== null && $from !== '') {
            $where[] = 'recorded_at >= ?';
            $params[] = $from;
            $types .= 's';
        }
        if ($to !== null && $to !== '') {
            $where[] = 'recorded_at <= ?';
            $params[] = $to;
            $types .= 's';
        }
        if ($metric !== null && $metric !== '') {
            $where[] = 'metric = ?';
            $params[] = $metric;
            $types .= 's';
        }

        $sql = 'SELECT id, device_id, module, metric, value, recorded_at FROM sensor_readings WHERE ' . implode(' AND ', $where) . ' ORDER BY recorded_at DESC LIMIT ' . (int) $limit;
        $stmt = $conn->prepare($sql);
        if ($params !== []) {
            $bound = [];
            foreach ($params as $key => $value) {
                $bound[$key] = &$params[$key];
            }
            $stmt->bind_param($types, ...$bound);
        }
        $stmt->execute();
        $result = $stmt->get_result();

        $readings = [];
        while ($row = $result->fetch_assoc()) {
            $readings[] = $row;
        }

        // Downsample if too many points (simple time-bucket averaging)
        if (count($readings) > $limit) {
            $readings = $this->downsampleReadings($readings, $limit);
        }

        return array_reverse($readings); // chronological
    }

    /**
     * Simple downsample: bucket by time and average.
     *
     * @param array<int, array> $readings
     * @return array<int, array>
     */
    private function downsampleReadings(array $readings, int $limit): array
    {
        if (count($readings) <= $limit) {
            return $readings;
        }

        $bucketSize = ceil(count($readings) / $limit);
        $buckets = [];
        $currentBucket = [];
        $bucketStart = null;

        foreach ($readings as $reading) {
            if ($bucketStart === null) {
                $bucketStart = $reading['recorded_at'];
            }
            $currentBucket[] = $reading;

            if (count($currentBucket) >= $bucketSize) {
                $buckets[] = $this->averageBucket($currentBucket);
                $currentBucket = [];
                $bucketStart = null;
            }
        }
        if ($currentBucket !== []) {
            $buckets[] = $this->averageBucket($currentBucket);
        }

        return array_slice($buckets, 0, $limit);
    }

    /**
     * Average a bucket of readings.
     */
    private function averageBucket(array $bucket): array
    {
        $first = $bucket[0];
        $sum = 0.0;
        foreach ($bucket as $r) {
            $sum += (float) $r['value'];
        }

        return [
            'id' => $first['id'],
            'device_id' => $first['device_id'],
            'module' => $first['module'],
            'metric' => $first['metric'],
            'value' => $sum / count($bucket),
            'recorded_at' => $first['recorded_at'],
        ];
    }

    /**
     * Apply the physical effect of a command to module state (static version for use in static closures).
     */
    private static function applyCommandEffectStatic(array &$state, array $cmd): void
    {
        $module = $cmd['module'];
        $action = $cmd['action'];
        $payload = $cmd['payload'] ? json_decode($cmd['payload'], true) : [];

        if ($module === 'flood' && $action === 'pump_on') {
            $state['flood']['pump'] = true;
            $state['flood']['auto'] = false;
            \App\Services\StateEvents::notify($state, 'Water Resources', 'Water pump started by device command.', 'warning');
        } elseif ($module === 'flood' && $action === 'pump_off') {
            $state['flood']['pump'] = false;
            \App\Services\StateEvents::notify($state, 'Water Resources', 'Water pump stopped by device command.', 'success');
        } elseif ($module === 'irrigation' && $action === 'pump_on') {
            $state['irrigation']['pump'] = true;
            $state['irrigation']['auto'] = false;
            \App\Services\StateEvents::notify($state, 'Smart Irrigation', 'Irrigation pump started by device command.', 'warning');
        } elseif ($module === 'irrigation' && $action === 'pump_off') {
            $state['irrigation']['pump'] = false;
            \App\Services\StateEvents::notify($state, 'Smart Irrigation', 'Irrigation pump stopped by device command.', 'success');
        }

        \App\Services\StateEvents::activity($state, "Device command executed: {$action}", $module);
    }

    /**
     * Apply the physical effect of a command to module state (instance version).
     */
    private function applyCommandEffect(array &$state, array $cmd): void
    {
        self::applyCommandEffectStatic($state, $cmd);
    }
}