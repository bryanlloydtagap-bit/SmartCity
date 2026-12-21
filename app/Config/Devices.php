<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Device telemetry validation bounds and module definitions.
 *
 * These are GENERIC ENGINEERING BOUNDS only — not hardware calibration values.
 * Real hardware calibration belongs in per-device firmware/config, not here.
 * Adjust these ranges if your sensors report different physical units.
 */
class Devices extends BaseConfig
{
    /**
     * Allowed modules and their metric definitions.
     * Each metric has [min, max, unit] for validation.
     *
     * @var array<string, array<string, array{min: float, max: float, unit: string}>>
     */
    public array $modules = [
        'flood' => [
            'level' => ['min' => 0.0, 'max' => 100.0, 'unit' => '%'],
        ],
        'irrigation' => [
            'moisture' => ['min' => 0.0, 'max' => 100.0, 'unit' => '%'],
            'water_litres' => ['min' => 0.0, 'max' => 10000.0, 'unit' => 'L'],
        ],
        'environment' => [
            'temperature' => ['min' => -10.0, 'max' => 60.0, 'unit' => '°C'],
            'humidity' => ['min' => 0.0, 'max' => 100.0, 'unit' => '%'],
        ],
    ];

    /**
     * Device type definitions.
     *
     * @var array<string, string>
     */
    public array $deviceTypes = [
        'sensor_node' => 'Sensor Node',
        'actuator' => 'Actuator',
        'camera' => 'Camera',
        'vision_bridge' => 'Vision Bridge',
        'arm' => 'Robotic Arm',
    ];

    /**
     * Default silence threshold (seconds) before a hardware-mode device is considered stale.
     * Can be overridden per-module in settings.max_silence_seconds.
     */
    public int $defaultMaxSilenceSeconds = 300;

    /**
     * Allowed range for max_silence_seconds (seconds).
     */
    public int $minMaxSilenceSeconds = 30;
    public int $maxMaxSilenceSeconds = 3600;

    /**
     * Maximum clock skew allowed for device_time (seconds).
     */
    public int $maxClockSkewSeconds = 30;

    /**
     * Number of days of raw sensor_readings to retain. Older rows are pruned
     * opportunistically during telemetry ingest, at most once per hour.
     * Override with devices.readingRetentionDays in .env (default 30 days).
     */
    public int $readingRetentionDays = 30;

    /**
     * Get metric definition for a module/metric.
     *
     * @return array{min: float, max: float, unit: string}|null
     */
    public function metricDefinition(string $module, string $metric): ?array
    {
        $module = strtolower(trim($module));
        $metric = strtolower(trim($metric));
        return $this->modules[$module][$metric] ?? null;
    }

    /**
     * Check if a module/metric is valid.
     */
    public function isValidMetric(string $module, string $metric): bool
    {
        return $this->metricDefinition($module, $metric) !== null;
    }

    /**
     * Get all valid metrics for a module.
     *
     * @return array<string, array{min: float, max: float, unit: string}>
     */
    public function metricsForModule(string $module): array
    {
        $module = strtolower(trim($module));
        return $this->modules[$module] ?? [];
    }

    /**
     * Get all valid modules.
     *
     * @return array<string>
     */
    public function validModules(): array
    {
        return array_keys($this->modules);
    }
}