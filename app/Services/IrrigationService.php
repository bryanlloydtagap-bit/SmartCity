<?php

namespace App\Services;

use App\Services\Storage\DatabaseStateStore;

final class IrrigationService
{
    public function __construct(private ?DatabaseStateStore $store = null) { $this->store ??= new DatabaseStateStore(); }
    public function state(): array { return $this->store->read()['irrigation']; }

    public function command(string $action, mixed $value = null): array
    {
        $self = $this;
        return $this->store->transact(static function (array &$state) use ($action, $value, $self): array {
            $irrigation = &$state['irrigation'];
            $settings = $state['settings'] ?? [];
            $moduleModes = $settings['module_modes'] ?? [];
            $isHardware = ($moduleModes['irrigation'] ?? 'simulation') === 'hardware';

            if ($action === 'auto' && is_bool($value)) {
                $irrigation['auto'] = $value;
            } elseif ($action === 'pump' && is_bool($value)) {
                // Direct pump control (manual override) - always applies locally
                // In hardware mode this should also enqueue a device command
                $irrigation['pump'] = $value; $irrigation['auto'] = false;
                StateEvents::notify($state, 'Smart Irrigation', 'Irrigation pump manually ' . ($value ? 'started.' : 'stopped.'), 'warning');
                if ($isHardware) {
                    $self->enqueuePumpCommand($state, $value ? 'pump_on' : 'pump_off');
                }
            } elseif ($action === 'thresholds' && is_array($value)) {
                $minimum = filter_var($value['minimum'] ?? null, FILTER_VALIDATE_INT);
                $stop = filter_var($value['stop_at'] ?? null, FILTER_VALIDATE_INT);
                if ($minimum === false || $stop === false || $minimum < 1 || $minimum >= $stop || $stop > 100) return ['ok' => false, 'error' => 'Set the minimum below the stop level, within 1–100%.'];
                $irrigation['minimum'] = $minimum; $irrigation['stop_at'] = $stop;
            } else {
                return ['ok' => false, 'error' => 'Unsupported irrigation command.'];
            }
            StateEvents::activity($state, 'Irrigation settings updated.', 'irrigation');
            unset($irrigation);
            return ['ok' => true];
        });
    }

    /**
     * Called from SimulationService tick when auto-pilot would toggle pump.
     * In hardware mode, enqueues a device command instead of direct state change.
     */
    public function autoPilotTick(): void
    {
        $self = $this;
        $this->store->transact(static function (array &$state) use ($self): void {
            $settings = $state['settings'] ?? [];
            $moduleModes = $settings['module_modes'] ?? [];
            $isHardware = ($moduleModes['irrigation'] ?? 'simulation') === 'hardware';

            if (! $isHardware) {
                // Simulation mode - original logic runs in SimulationService::tick()
                return;
            }

            $irrigation = &$state['irrigation'];
            if (! $irrigation['auto']) return;

            $pumpShouldRun = false;
            if (! $irrigation['pump'] && $irrigation['moisture'] < $irrigation['minimum']) {
                $pumpShouldRun = true;
            } elseif ($irrigation['pump'] && $irrigation['moisture'] >= $irrigation['stop_at']) {
                $pumpShouldRun = false;
            } else {
                return; // No change needed
            }

            if ($pumpShouldRun !== $irrigation['pump']) {
                // In hardware mode, enqueue command instead of direct toggle
                $self->enqueuePumpCommand($state, $pumpShouldRun ? 'pump_on' : 'pump_off');
            }
        });
    }

    private function enqueuePumpCommand(array &$state, string $action): void
    {
        // Find active actuator device for irrigation module
        $devices = $state['devices'] ?? [];
        $actuatorId = null;
        foreach ($devices as $device) {
            if ($device['active'] && ($device['module'] ?? null) === 'irrigation' && in_array($device['type'], ['actuator', 'arm'], true)) {
                $actuatorId = $device['id'];
                break;
            }
        }

        if ($actuatorId === null) {
            StateEvents::notify($state, 'Smart Irrigation', 'Cannot ' . ($action === 'pump_on' ? 'start' : 'stop') . ' pump: no active actuator device for irrigation module.', 'danger');
            StateEvents::activity($state, 'Auto-pilot failed: no actuator for irrigation', 'irrigation');
            return;
        }

        $commandId = bin2hex(random_bytes(20));
        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', strtotime('+60 seconds'));

        $state['device_commands'] ??= [];
        $state['device_commands'][$commandId] = [
            'id' => $commandId,
            'device_id' => $actuatorId,
            'module' => 'irrigation',
            'action' => $action,
            'payload' => null,
            'status' => 'pending',
            'created_at' => $now,
            'delivered_at' => null,
            'acked_at' => null,
            'expires_at' => $expiresAt,
            'result' => null,
        ];

        StateEvents::notify($state, 'Smart Irrigation', 'Irrigation pump ' . ($action === 'pump_on' ? 'start' : 'stop') . ' command enqueued for device.', 'info');
        StateEvents::activity($state, "Auto-pilot enqueued {$action} for irrigation", 'irrigation');
    }
}