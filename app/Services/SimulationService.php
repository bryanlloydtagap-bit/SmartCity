<?php

namespace App\Services;

use App\Services\Contracts\DeviceGateway;
use App\Services\Storage\DatabaseStateStore;

/** Deterministic service boundary for simulated or future physical devices. */
final class SimulationService implements DeviceGateway
{
    private DatabaseStateStore $store;

    public function __construct(?DatabaseStateStore $store = null)
    {
        $this->store = $store ?? new DatabaseStateStore();
    }

    public function state(): array
    {
        return $this->store->read();
    }

    public function tick(): array
    {
        $store = $this->store;
        $this->store->transact(static function (array &$state) use ($store): void {
            $settings = $state['settings'] ?? [];
            $simulationEnabled = (bool) ($settings['simulation_enabled'] ?? true);
            $moduleModes = $settings['module_modes'] ?? [];
            $maxSilence = (int) ($settings['max_silence_seconds'] ?? 300);
            $maxSilence = max(30, min(3600, $maxSilence));

            // ---- Flood / Water Resources ----
            $floodMode = $moduleModes['flood'] ?? 'simulation';
            if ($floodMode === 'simulation') {
                if ($simulationEnabled) {
                    $flood = &$state['flood'];
                    $flood['level'] = max(0, min(100, $flood['level'] + random_int(-3, 5) - ($flood['pump'] ? 6 : 0)));
                    if ($flood['auto'] && ! $flood['pump'] && $flood['level'] >= $flood['critical']) {
                        $flood['pump'] = true; $flood['alarm'] = true;
                        StateEvents::notify($state, 'Water Resources', 'Critical water level reached. Water pump activated.', 'danger');
                        StateEvents::activity($state, 'Flood pump activated automatically.', 'flood');
                    } elseif ($flood['auto'] && $flood['pump'] && $flood['level'] <= $flood['safe']) {
                        $flood['pump'] = false; $flood['alarm'] = false;
                        StateEvents::notify($state, 'Water Resources', 'Water level is safe. Pump stopped.', 'success');
                        StateEvents::activity($state, 'Flood pump stopped automatically.', 'flood');
                    }
                    self::history($flood, ['level' => $flood['level']]);
                    unset($flood);
                }
            } else {
                // Hardware mode: run staleness check even when simulation is paused
                self::checkStaleness($state, 'flood', $maxSilence);
            }

            // ---- Smart Irrigation ----
            $irrigationMode = $moduleModes['irrigation'] ?? 'simulation';
            if ($irrigationMode === 'simulation') {
                if ($simulationEnabled) {
                    $irrigation = &$state['irrigation'];
                    $irrigation['moisture'] = max(0, min(100, $irrigation['moisture'] - random_int(0, 2) + ($irrigation['pump'] ? 7 : 0)));
                    if ($irrigation['pump']) $irrigation['water_litres'] += 2;
                    if ($irrigation['auto'] && ! $irrigation['pump'] && $irrigation['moisture'] < $irrigation['minimum']) {
                        $irrigation['pump'] = true; StateEvents::notify($state, 'Smart Irrigation', 'Soil moisture is low. Irrigation pump started.', 'warning');
                    } elseif ($irrigation['auto'] && $irrigation['pump'] && $irrigation['moisture'] >= $irrigation['stop_at']) {
                        $irrigation['pump'] = false; StateEvents::notify($state, 'Smart Irrigation', 'Soil moisture target reached. Irrigation pump stopped.', 'success');
                    }
                    self::history($irrigation, ['moisture' => $irrigation['moisture'], 'water_litres' => $irrigation['water_litres']]);
                    unset($irrigation);
                }
            } else {
                // Hardware mode: run staleness check even when simulation is paused
                self::checkStaleness($state, 'irrigation', $maxSilence);
            }

            // ---- Soil & Environment ----
            $environmentMode = $moduleModes['environment'] ?? 'simulation';
            if ($environmentMode === 'simulation') {
                if ($simulationEnabled) {
                    $environment = &$state['environment'];
                    $environment['temperature'] = round(max(18, min(38, $environment['temperature'] + random_int(-4, 4) / 10)), 1);
                    $environment['humidity'] = max(25, min(100, $environment['humidity'] + random_int(-2, 2)));
                    self::history($environment, ['temperature' => $environment['temperature'], 'humidity' => $environment['humidity']]);
                    unset($environment);
                }
            } else {
                // Hardware mode: run staleness check even when simulation is paused
                self::checkStaleness($state, 'environment', $maxSilence);
            }

            $state['last_tick'] = date(DATE_ATOM);
        });

        // Run auto-pilot for hardware mode modules (enqueues commands if needed).
        // These run in their own transactions, outside the tick transaction above,
        // and are intentionally not gated on simulation_enabled.
        (new FloodControlService($store))->autoPilotTick();
        (new IrrigationService($store))->autoPilotTick();

        // Sweep expired device commands even when simulation is paused.
        (new \App\Services\DeviceCommandService($store))->sweepExpired();

        return $this->state();
    }

    public function command(string $module, string $action, mixed $value = null): array
    {
        $service = match ($module) {
            'flood' => new FloodControlService($this->store),
            'irrigation' => new IrrigationService($this->store),
            default => null,
        };
        if ($service === null) return ['ok' => false, 'error' => 'Unknown facility or action.'];

        return $service->command($action, $value);
    }

    /**
     * Check if a hardware-mode module has gone stale (no telemetry received).
     * Emits a one-time notification on transition to stale, and another on recovery.
     */
    private static function checkStaleness(array &$state, string $module, int $maxSilence): void
    {
        $lastReading = $state[$module]['last_reading_at'] ?? null;
        $wasStale = $state[$module]['was_stale'] ?? false;
        $now = new \DateTime();

        if ($lastReading === null) {
            // No reading ever received - consider stale if module is in hardware mode
            if (! $wasStale) {
                $state[$module]['was_stale'] = true;
                StateEvents::notify($state, ucfirst($module), ucfirst($module) . ' device has not reported any data yet.', 'warning');
                StateEvents::activity($state, ucfirst($module) . ' device staleness detected (no data).', $module);
            }
            return;
        }

        try {
            $lastDt = new \DateTime($lastReading);
            $silence = $now->getTimestamp() - $lastDt->getTimestamp();

            if ($silence > $maxSilence) {
                // Currently stale
                if (! $wasStale) {
                    $state[$module]['was_stale'] = true;
                    StateEvents::notify($state, ucfirst($module), ucfirst($module) . " device silent for {$silence}s (threshold: {$maxSilence}s).", 'danger');
                    StateEvents::activity($state, ucfirst($module) . ' device went stale.', $module);
                }
            } else {
                // Recovered
                if ($wasStale) {
                    $state[$module]['was_stale'] = false;
                    StateEvents::notify($state, ucfirst($module), ucfirst($module) . ' device is back online.', 'success');
                    StateEvents::activity($state, ucfirst($module) . ' device recovered from staleness.', $module);
                }
            }
        } catch (\Throwable) {
            // Invalid timestamp format - treat as stale
            if (! $wasStale) {
                $state[$module]['was_stale'] = true;
                StateEvents::notify($state, ucfirst($module), ucfirst($module) . ' device timestamp invalid.', 'warning');
                StateEvents::activity($state, ucfirst($module) . ' device timestamp invalid.', $module);
            }
        }
    }

    private static function history(array &$module, array $reading): void
    {
        array_unshift($module['history'], ['time' => date('H:i:s')] + $reading);
        $module['history'] = array_slice($module['history'], 0, 40);
    }
}