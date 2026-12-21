<?php

namespace App\Services;

use App\Services\Contracts\StateStore;
use App\Services\Storage\DatabaseStateStore;
use Config\Devices;
use Config\Robot;

/**
 * Device authentication and registry service.
 *
 * - Devices are provisioned by admins via the UI; a 32-byte random token is
 *   generated, shown ONCE, and stored as SHA-256 hex in devices.token_hash.
 * - Device requests present the plaintext token in the X-Device-Token header.
 * - Comparison uses hash_equals (constant-time) against the stored hash.
 * - Legacy bridge: X-Robot-Token matching Config\Robot::deviceToken is accepted
 *   as a synthetic legacy robot principal (robot endpoints only).
 */
final class DeviceAuthService
{
    private StateStore $store;

    public function __construct(?StateStore $store = null)
    {
        $this->store = $store ?? new DatabaseStateStore();
    }

    /**
     * Authenticate a device request.
     *
     * @param string $headerToken Value of X-Device-Token or X-Robot-Token header
     * @param string $headerName  Which header was provided ('X-Device-Token' or 'X-Robot-Token')
     *
     * @return array{ok: bool, device?: array, principal?: string, error?: string}
     *         ok=true: device array with id, name, type, module, active, etc.
     *         ok=false: error message
     */
    public function authenticate(string $headerToken, string $headerName = 'X-Device-Token'): array
    {
        $token = trim($headerToken);

        // Legacy robot token bridge
        if ($headerName === 'X-Robot-Token') {
            $robotConfig = config(Robot::class);
            $expectedRobotToken = trim((string) $robotConfig->deviceToken);
            if ($expectedRobotToken !== '' && hash_equals($expectedRobotToken, $token)) {
                return [
                    'ok' => true,
                    'principal' => 'legacy_robot',
                    'device' => [
                        'id' => 'legacy_robot',
                        'name' => 'Legacy Robot (ESP32-CAM/Arm)',
                        'type' => 'arm',
                        'module' => 'robot',
                        'active' => true,
                        'legacy' => true,
                    ],
                ];
            }
        }

        if ($token === '') {
            return ['ok' => false, 'error' => 'Missing device token.'];
        }

        // Look up by SHA-256 hash
        $tokenHash = hash('sha256', $token);
        $state = $this->store->read();
        $devices = $state['devices'] ?? [];

        foreach ($devices as $device) {
            if (! $device['active']) {
                continue;
            }
            if (hash_equals((string) ($device['token_hash'] ?? ''), $tokenHash)) {
                return ['ok' => true, 'device' => $device, 'principal' => 'device'];
            }
        }

        return ['ok' => false, 'error' => 'Invalid or inactive device token.'];
    }

    /**
     * Provision a new device.
     *
     * @param array{name: string, type: string, module?: string, location?: string, display_order?: int} $data
     * @return array{ok: bool, device?: array, token?: string, error?: string}
     */
    public function provisionDevice(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $type = trim((string) ($data['type'] ?? ''));
        $module = isset($data['module']) ? trim((string) $data['module']) : null;
        $location = isset($data['location']) ? trim((string) $data['location']) : null;
        $displayOrder = (int) ($data['display_order'] ?? 0);

        if ($name === '') {
            return ['ok' => false, 'error' => 'Device name is required.'];
        }
        if ($type === '') {
            return ['ok' => false, 'error' => 'Device type is required.'];
        }

        $devicesConfig = config(Devices::class);
        if (! isset($devicesConfig->deviceTypes[$type])) {
            return ['ok' => false, 'error' => 'Invalid device type.'];
        }

        if ($module !== null && $module !== '') {
            $module = strtolower($module);
            if (! in_array($module, $devicesConfig->validModules(), true)) {
                return ['ok' => false, 'error' => 'Invalid module.'];
            }
        }

        // Generate 32-byte (256-bit) token
        $token = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $token);
        $id = bin2hex(random_bytes(20)); // 40 hex chars

        $device = [
            'id' => $id,
            'name' => $name,
            'type' => $type,
            'module' => $module,
            'location' => $location,
            'token_hash' => $tokenHash,
            'active' => true,
            'last_seen_at' => null,
            'last_ip' => null,
            'firmware' => null,
            'metadata' => null,
            'display_order' => $displayOrder,
        ];

        $result = $this->store->transact(static function (array &$state) use ($device): bool {
            $state['devices'] ??= [];
            $state['devices'][$device['id']] = $device;
            return true;
        });

        if (! $result) {
            return ['ok' => false, 'error' => 'Failed to persist device.'];
        }

        // Return the plaintext token ONCE (device without token_hash)
        $deviceForResponse = $device;
        unset($deviceForResponse['token_hash']);
        return ['ok' => true, 'device' => $deviceForResponse, 'token' => $token];
    }

    /**
     * Get all devices (for admin UI).
     *
     * @return array<int, array>
     */
    public function listDevices(): array
    {
        $state = $this->store->read();
        $devices = $state['devices'] ?? [];

        // Sort by display_order then id
        uasort($devices, static function (array $a, array $b): int {
            $ao = (int) ($a['display_order'] ?? 0);
            $bo = (int) ($b['display_order'] ?? 0);
            if ($ao !== $bo) return $ao <=> $bo;
            return strcmp((string) $a['id'], (string) $b['id']);
        });

        // Remove token_hash from response
        $result = [];
        foreach ($devices as $device) {
            $d = $device;
            unset($d['token_hash']);
            $result[] = $d;
        }

        return array_values($result);
    }

    /**
     * Get a single device by ID (without token_hash).
     */
    public function getDevice(string $id): ?array
    {
        $state = $this->store->read();
        $device = $state['devices'][$id] ?? null;
        if ($device === null) {
            return null;
        }
        unset($device['token_hash']);
        return $device;
    }

    /**
     * Update device active status.
     */
    public function setDeviceStatus(string $id, bool $active): array
    {
        $result = $this->store->transact(static function (array &$state) use ($id, $active): array {
            if (! isset($state['devices'][$id])) {
                return ['ok' => false, 'error' => 'Device not found.'];
            }
            $state['devices'][$id]['active'] = $active;
            return ['ok' => true];
        });

        return $result;
    }

    /**
     * Rotate device token (generates new token, invalidates old immediately).
     *
     * @return array{ok: bool, token?: string, error?: string}
     */
    public function rotateToken(string $id): array
    {
        $result = $this->store->transact(static function (array &$state) use ($id): array {
            if (! isset($state['devices'][$id])) {
                return ['ok' => false, 'error' => 'Device not found.'];
            }

            $newToken = bin2hex(random_bytes(32));
            $state['devices'][$id]['token_hash'] = hash('sha256', $newToken);

            return ['ok' => true, 'token' => $newToken];
        });

        return $result;
    }

    /**
     * Update device last_seen and metadata (called from telemetry ingestion).
     */
    public function updateDeviceHeartbeat(string $deviceId, array $meta = []): void
    {
        $this->store->transact(static function (array &$state) use ($deviceId, $meta): void {
            if (! isset($state['devices'][$deviceId])) {
                return;
            }
            $now = date('Y-m-d H:i:s');
            $state['devices'][$deviceId]['last_seen_at'] = $now;
            $state['devices'][$deviceId]['last_ip'] = $meta['ip'] ?? null;
            if (isset($meta['firmware'])) {
                $state['devices'][$deviceId]['firmware'] = (string) $meta['firmware'];
            }
            if (isset($meta['metadata'])) {
                $state['devices'][$deviceId]['metadata'] = json_encode($meta['metadata']);
            }
        });
    }

    /**
     * Get active devices for a specific module (used for command routing).
     *
     * @return array<int, array>
     */
    public function getActiveDevicesForModule(string $module): array
    {
        $state = $this->store->read();
        $devices = $state['devices'] ?? [];

        $result = [];
        foreach ($devices as $device) {
            if ($device['active'] && ($device['module'] ?? null) === $module) {
                $d = $device;
                unset($d['token_hash']);
                $result[] = $d;
            }
        }

        return $result;
    }
}