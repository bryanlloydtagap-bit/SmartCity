<?php

namespace App\Services;

use App\Services\Storage\DatabaseStateStore;

final class FloodControlService
{
    public function __construct(private ?DatabaseStateStore $store = null) { $this->store ??= new DatabaseStateStore(); }
    public function state(): array { return $this->store->read()['flood']; }

    public function command(string $action, mixed $value = null): array
    {
        $self = $this;
        return $this->store->transact(static function (array &$state) use ($action, $value, $self): array {
            $flood = &$state['flood'];
            $settings = $state['settings'] ?? [];
            $moduleModes = $settings['module_modes'] ?? [];
            $isHardware = ($moduleModes['flood'] ?? 'simulation') === 'hardware';

            if ($action === 'thresholds' && is_array($value)) {
                $warn = filter_var($value['warn'] ?? null, FILTER_VALIDATE_INT);
                $critical = filter_var($value['critical'] ?? null, FILTER_VALIDATE_INT);
                $safe = filter_var($value['safe'] ?? null, FILTER_VALIDATE_INT);
                if ($warn === false || $critical === false || $safe === false || $safe < 0 || $safe >= $warn || $warn >= $critical || $critical > 100) {
                    return ['ok' => false, 'error' => 'Set safe < warning < critical, within 0–100%.'];
                }
                $flood['warn'] = $warn; $flood['critical'] = $critical; $flood['safe'] = $safe;
            } elseif ($action === 'auto' && is_bool($value)) {
                $flood['auto'] = $value;
            } elseif ($action === 'pump' && is_bool($value)) {
                // Direct pump control (manual override) - always applies locally
                // In hardware mode this should also enqueue a device command
                $flood['pump'] = $value; $flood['auto'] = false;
                StateEvents::notify($state, 'Water Resources', 'Water pump manually ' . ($value ? 'started.' : 'stopped.'), 'warning');
                if ($isHardware) {
                    $self->enqueuePumpCommand($state, $value ? 'pump_on' : 'pump_off');
                }
            } else {
                return ['ok' => false, 'error' => 'Unsupported flood control command.'];
            }
            StateEvents::activity($state, 'Flood control settings updated.', 'flood');
            unset($flood);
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
            $isHardware = ($moduleModes['flood'] ?? 'simulation') === 'hardware';

            if (! $isHardware) {
                // Simulation mode - original logic runs in SimulationService::tick()
                return;
            }

            $flood = &$state['flood'];
            if (! $flood['auto']) return;

            $pumpShouldRun = false;
            if (! $flood['pump'] && $flood['level'] >= $flood['critical']) {
                $pumpShouldRun = true;
            } elseif ($flood['pump'] && $flood['level'] <= $flood['safe']) {
                $pumpShouldRun = false;
            } else {
                return; // No change needed
            }

            if ($pumpShouldRun !== $flood['pump']) {
                // In hardware mode, enqueue command instead of direct toggle
                $self->enqueuePumpCommand($state, $pumpShouldRun ? 'pump_on' : 'pump_off');
            }
        });
    }

    private function enqueuePumpCommand(array &$state, string $action): void
    {
        // Find active actuator device for flood module
        $devices = $state['devices'] ?? [];
        $actuatorId = null;
        foreach ($devices as $device) {
            if ($device['active'] && ($device['module'] ?? null) === 'flood' && in_array($device['type'], ['actuator', 'arm'], true)) {
                $actuatorId = $device['id'];
                break;
            }
        }

        if ($actuatorId === null) {
            StateEvents::notify($state, 'Water Resources', 'Cannot ' . ($action === 'pump_on' ? 'start' : 'stop') . ' pump: no active actuator device for flood module.', 'danger');
            StateEvents::activity($state, 'Auto-pilot failed: no actuator for flood', 'flood');
            return;
        }

        $commandId = bin2hex(random_bytes(20));
        $now = date('Y-m-d H:i:s');
        $expiresAt = date('Y-m-d H:i:s', strtotime('+60 seconds'));

        $state['device_commands'] ??= [];
        $state['device_commands'][$commandId] = [
            'id' => $commandId,
            'device_id' => $actuatorId,
            'module' => 'flood',
            'action' => $action,
            'payload' => null,
            'status' => 'pending',
            'created_at' => $now,
            'delivered_at' => null,
            'acked_at' => null,
            'expires_at' => $expiresAt,
            'result' => null,
        ];

        StateEvents::notify($state, 'Water Resources', 'Pump ' . ($action === 'pump_on' ? 'start' : 'stop') . ' command enqueued for device.', 'info');
        StateEvents::activity($state, "Auto-pilot enqueued {$action} for flood", 'flood');
    }
}