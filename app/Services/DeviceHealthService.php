<?php

namespace App\Services;

/**
 * Compact, server-side health summary for modules and devices.
 *
 * All online/stale decisions are computed from server time against the
 * configured max_silence_seconds (clamped 30..3600), never from client clocks.
 */
final class DeviceHealthService
{
    private const MODULES = ['flood', 'irrigation', 'environment'];
    private const DEFAULT_MAX_SILENCE_SECONDS = 300;
    private const MIN_MAX_SILENCE_SECONDS = 30;
    private const MAX_MAX_SILENCE_SECONDS = 3600;

    /**
     * @return array{
     *   modules: array<string, array{mode: string, last_reading_at: ?string, stale: bool}>,
     *   devices: array<int, array{id: string, name: string, active: bool, last_seen_at: ?string, online: bool}>
     * }
     */
    public function summary(array $state): array
    {
        $settings = is_array($state['settings'] ?? null) ? $state['settings'] : [];
        $maxSilence = (int) ($settings['max_silence_seconds'] ?? self::DEFAULT_MAX_SILENCE_SECONDS);
        $maxSilence = max(self::MIN_MAX_SILENCE_SECONDS, min(self::MAX_MAX_SILENCE_SECONDS, $maxSilence));
        $now = time();

        $moduleModes = is_array($settings['module_modes'] ?? null) ? $settings['module_modes'] : [];
        $modules = [];
        foreach (self::MODULES as $module) {
            $mode = (string) ($moduleModes[$module] ?? 'simulation');
            if (! in_array($mode, ['simulation', 'hardware'], true)) {
                $mode = 'simulation';
            }

            $lastReading = $state[$module]['last_reading_at'] ?? null;
            $lastReading = is_string($lastReading) && trim($lastReading) !== '' ? $lastReading : null;

            $stale = false;
            if ($mode === 'hardware') {
                if ($lastReading === null) {
                    $stale = true;
                } else {
                    $lastTs = strtotime($lastReading);
                    $stale = $lastTs === false || ($now - $lastTs) > $maxSilence;
                }
            }

            $modules[$module] = [
                'mode' => $mode,
                'last_reading_at' => $lastReading,
                'stale' => $stale,
            ];
        }

        $devices = [];
        foreach (($state['devices'] ?? []) as $device) {
            if (! is_array($device)) {
                continue;
            }
            $lastSeen = $device['last_seen_at'] ?? null;
            $lastSeen = is_string($lastSeen) && trim($lastSeen) !== '' ? $lastSeen : null;

            $online = false;
            if ($lastSeen !== null) {
                $lastTs = strtotime($lastSeen);
                $online = $lastTs !== false && ($now - $lastTs) <= $maxSilence;
            }

            $devices[] = [
                'id' => (string) ($device['id'] ?? ''),
                'name' => (string) ($device['name'] ?? ''),
                'active' => (bool) ($device['active'] ?? false),
                'last_seen_at' => $lastSeen,
                'online' => $online,
            ];
        }

        return [
            'modules' => $modules,
            'devices' => $devices,
        ];
    }
}
