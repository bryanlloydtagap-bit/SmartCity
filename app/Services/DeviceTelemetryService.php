<?php

namespace App\Services;

use App\Services\Contracts\StateStore;
use App\Services\Storage\DatabaseStateStore;
use Config\Devices;

/**
 * Device telemetry ingestion service.
 *
 * Validates and stores device telemetry readings into the sensor_readings table
 * and updates the module's 40-point history window. Rejected readings are logged
 * but never written to state.
 */
final class DeviceTelemetryService
{
    private StateStore $store;

    public function __construct(?StateStore $store = null)
    {
        $this->store = $store ?? new DatabaseStateStore();
    }

    /**
     * Process telemetry from a device.
     *
     * @param array{id: string, module: string, name: string, type: string} $device
     * @param array{device_time?: string, readings: array<int, array{module: string, metric: string, value: float|int}>, meta?: array} $payload
     *
     * @return array{ok: bool, accepted: int, rejected: array<int, array{index: int, reason: string}>, commands: array<int, array>}
     */
    public function ingest(array $device, array $payload): array
    {
        $deviceTime = $payload['device_time'] ?? null;
        $readings = $payload['readings'] ?? [];
        $meta = $payload['meta'] ?? [];

        if (! is_array($readings) || $readings === [] || ! array_is_list($readings)) {
            return [
                'ok' => false,
                'accepted' => 0,
                'rejected' => [[ 'index' => -1, 'reason' => 'readings must be a non-empty array' ]],
                'commands' => [],
            ];
        }

        // Validate device_time clock skew if provided
        if ($deviceTime !== null && $deviceTime !== '') {
            $skew = $this->validateClockSkew($deviceTime);
            if ($skew !== null) {
                return [
                    'ok' => false,
                    'accepted' => 0,
                    'rejected' => [[ 'index' => -1, 'reason' => $skew ]],
                    'commands' => [],
                ];
            }
        }

        $devicesConfig = config(Devices::class);
        $accepted = 0;
        $rejected = [];

        foreach ($readings as $index => $reading) {
            if (! is_array($reading)) {
                $rejected[] = ['index' => $index, 'reason' => 'Reading must be an object.'];
                continue;
            }
            $result = $this->validateAndStoreReading($device, $reading, $devicesConfig);
            if ($result['ok']) {
                $accepted++;
            } else {
                $rejected[] = ['index' => $index, 'reason' => $result['reason']];
            }
        }

        // Update device heartbeat
        $this->updateDeviceHeartbeat($device, $meta);

        // Opportunistically prune expired raw readings (at most once per hour).
        $this->pruneOldReadings();

        // Get pending commands for this device
        $commands = $this->getPendingCommands($device['id']);

        // Mark commands as delivered
        if ($commands !== []) {
            $this->markCommandsDelivered($device['id'], array_column($commands, 'id'));
        }

        return [
            'ok' => true,
            'accepted' => $accepted,
            'rejected' => $rejected,
            'commands' => $commands,
        ];
    }

    /**
     * Get pending (undelivered, unexpired) commands for a device.
     *
     * @return array<int, array>
     */
    public function getPendingCommands(string $deviceId): array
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

        return $result;
    }

    /**
     * Acknowledge a command from a device.
     *
     * @param array{id: string, module: string} $device
     * @param array{status: string, result?: mixed} $ack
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

            return ['ok' => true];
        });
    }

    /**
     * Validate and store a single reading.
     */
    private function validateAndStoreReading(array $device, array $reading, Devices $devicesConfig): array
    {
        $moduleRaw = $reading['module'] ?? '';
        $metricRaw = $reading['metric'] ?? '';
        if (! is_string($moduleRaw) || ! is_string($metricRaw)) {
            return ['ok' => false, 'reason' => 'Module and metric must be strings.'];
        }
        $module = strtolower(trim($moduleRaw));
        $metric = strtolower(trim($metricRaw));
        $value = $reading['value'] ?? null;

        // Device must be bound to this module
        if ($device['module'] !== $module) {
            return ['ok' => false, 'reason' => "Device is not bound to module '$module'."];
        }

        // Module must be valid
        $metricDef = $devicesConfig->metricDefinition($module, $metric);
        if ($metricDef === null) {
            return ['ok' => false, 'reason' => "Invalid module/metric combination: $module/$metric."];
        }

        // Value must be numeric and finite
        if (! is_numeric($value)) {
            return ['ok' => false, 'reason' => 'Value must be numeric.'];
        }
        $valueFloat = (float) $value;
        if (! is_finite($valueFloat)) {
            return ['ok' => false, 'reason' => 'Value must be finite.'];
        }

        // Check bounds
        if ($valueFloat < $metricDef['min'] || $valueFloat > $metricDef['max']) {
            return ['ok' => false, 'reason' => "Value {$valueFloat} {$metricDef['unit']} outside allowed range [{$metricDef['min']}, {$metricDef['max']} {$metricDef['unit']}]."];
        }

        // Store in sensor_readings table (append-only)
        $this->storeReadingInDb($device['id'], $module, $metric, $valueFloat);

        // Update module state history window + last_reading_at + current metric value
        $this->store->transact(static function (array &$state) use ($module, $metric, $valueFloat): void {
            $state[$module] ??= [];
            $state[$module]['last_reading_at'] = date(DATE_ATOM);
            $state[$module]['history'] ??= [];

            // Update the current metric value (e.g., moisture, temperature, level)
            if ($metric === 'moisture') {
                $state['irrigation']['moisture'] = $valueFloat;
            } elseif ($metric === 'level') {
                $state['flood']['level'] = $valueFloat;
            } elseif ($metric === 'temperature') {
                $state['environment']['temperature'] = $valueFloat;
            } elseif ($metric === 'humidity') {
                $state['environment']['humidity'] = $valueFloat;
            } elseif ($metric === 'water_litres') {
                $state['irrigation']['water_litres'] = $valueFloat;
            }

            // Add to history window (same format as SimulationService)
            $historyKey = $metric === 'level' ? 'level' : $metric;
            $readingEntry = ['time' => date('H:i:s'), $historyKey => $valueFloat];
            if ($metric === 'water_litres') {
                $readingEntry = ['time' => date('H:i:s'), 'moisture' => $state['irrigation']['moisture'] ?? 0, 'water_litres' => $valueFloat];
            }
            array_unshift($state[$module]['history'], $readingEntry);
            $state[$module]['history'] = array_slice($state[$module]['history'], 0, 40);
        });

        // Notify staleness recovery if this was the first reading after being stale
        $this->checkStalenessRecovery($module);

        return ['ok' => true];
    }

    /**
     * Store reading in sensor_readings table.
     */
    private function storeReadingInDb(string $deviceId, string $module, string $metric, float $value): void
    {
        $conn = $this->store->connection();
        if ($conn === null) {
            // No database connection available (e.g., in-memory test store)
            return;
        }
        $stmt = $conn->prepare('INSERT INTO sensor_readings (device_id, module, metric, value, recorded_at) VALUES (?, ?, ?, ?, ?)');
        $recordedAt = date('Y-m-d H:i:s');
        $this->executeStatement($stmt, [$deviceId, $module, $metric, $value, $recordedAt]);
    }

    /**
     * Opportunistically delete readings older than the configured retention
     * window, at most once per hour (tracked in settings JSON).
     */
    private function pruneOldReadings(): void
    {
        $conn = $this->store->connection();
        if ($conn === null) {
            return;
        }

        $days = (int) config(Devices::class)->readingRetentionDays;
        if ($days < 1) {
            $days = 30;
        }

        $now = time();
        $this->store->transact(static function (array &$state) use ($conn, $now, $days): void {
            $state['settings'] ??= [];
            $lastRun = $state['settings']['last_readings_prune_at'] ?? null;
            if (is_string($lastRun) && $lastRun !== '') {
                $lastTs = strtotime($lastRun);
                if ($lastTs !== false && ($now - $lastTs) < 3600) {
                    return;
                }
            }
            $state['settings']['last_readings_prune_at'] = date(DATE_ATOM, $now);
            // $days is an int cast and guarded >= 1, so embedding it is safe.
            $conn->query('DELETE FROM sensor_readings WHERE recorded_at < NOW() - INTERVAL ' . $days . ' DAY');
        });
    }

    /**
     * Bind and execute a prepared statement with scalar parameters.
     */
    private function executeStatement(\mysqli_stmt $stmt, array $params): void
    {
        if ($params !== []) {
            $types = '';
            $bound = [];
            foreach ($params as $param) {
                $types .= is_int($param) ? 'i' : (is_float($param) ? 'd' : 's');
                $bound[] = $param;
            }
            $refs = [];
            foreach ($bound as $key => $value) {
                $refs[$key] = &$bound[$key];
            }
            $stmt->bind_param($types, ...$refs);
        }
        $stmt->execute();
    }

    /**
     * Update device heartbeat metadata.
     */
    private function updateDeviceHeartbeat(array $device, array $meta): void
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $this->store->transact(static function (array &$state) use ($device, $meta, $ip): void {
            if (! isset($state['devices'][$device['id']])) {
                return;
            }
            $now = date('Y-m-d H:i:s');
            $state['devices'][$device['id']]['last_seen_at'] = $now;
            $state['devices'][$device['id']]['last_ip'] = $ip;
            if (isset($meta['firmware'])) {
                $state['devices'][$device['id']]['firmware'] = (string) $meta['firmware'];
            }
            if (isset($meta['metadata'])) {
                $state['devices'][$device['id']]['metadata'] = json_encode($meta['metadata']);
            }
        });
    }

    /**
     * Mark commands as delivered.
     */
    private function markCommandsDelivered(string $deviceId, array $commandIds): void
    {
        $now = date('Y-m-d H:i:s');
        $this->store->transact(static function (array &$state) use ($deviceId, $commandIds, $now): void {
            $commands = $state['device_commands'] ?? [];
            foreach ($commandIds as $cmdId) {
                if (isset($commands[$cmdId]) && $commands[$cmdId]['device_id'] === $deviceId) {
                    $commands[$cmdId]['status'] = 'delivered';
                    $commands[$cmdId]['delivered_at'] = $now;
                }
            }
            $state['device_commands'] = $commands;
        });
    }

    /**
     * Check and notify staleness recovery for a module.
     */
    private function checkStalenessRecovery(string $module): void
    {
        $this->store->transact(static function (array &$state) use ($module): void {
            if (($state[$module]['was_stale'] ?? false) === true) {
                $state[$module]['was_stale'] = false;
                \App\Services\StateEvents::notify($state, $module, ucfirst($module) . ' device is back online.', 'success');
                \App\Services\StateEvents::activity($state, ucfirst($module) . ' device recovered from staleness.', $module);
            }
        });
    }

    /**
     * Validate device_time clock skew.
     */
    private function validateClockSkew(string $deviceTime): ?string
    {
        $devicesConfig = config(Devices::class);
        $maxSkew = $devicesConfig->maxClockSkewSeconds;

        try {
            $deviceDt = new \DateTime($deviceTime);
            $now = new \DateTime();
            $diff = abs($now->getTimestamp() - $deviceDt->getTimestamp());
            if ($diff > $maxSkew) {
                return "Device clock skew {$diff}s exceeds maximum {$maxSkew}s.";
            }
        } catch (\Throwable) {
            return 'Invalid device_time format. Use ISO 8601.';
        }

        return null;
    }

    /**
     * Apply the physical effect of a command to module state.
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
}