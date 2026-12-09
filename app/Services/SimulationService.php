<?php

namespace App\Services;

use App\Services\Contracts\DeviceGateway;
use App\Services\Storage\JsonStateStore;

/** Deterministic service boundary for simulated or future physical devices. */
final class SimulationService implements DeviceGateway
{
    private JsonStateStore $store;

    public function __construct(?JsonStateStore $store = null)
    {
        $this->store = $store ?? new JsonStateStore();
    }

    public function state(): array
    {
        return $this->store->read();
    }

    public function tick(): array
    {
        $this->store->transact(static function (array &$state): void {
            if (! $state['settings']['simulation_enabled']) return;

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

            foreach ($state['parking']['slots'] as &$slot) {
                if ($slot['status'] !== 'reserved' && random_int(1, 12) === 1) $slot['status'] = $slot['status'] === 'occupied' ? 'available' : 'occupied';
            }
            unset($slot);

            foreach ($state['waste']['bins'] as &$bin) {
                if ($bin['status'] !== 'Collected') $bin['fill'] = min(100, $bin['fill'] + random_int(0, 3));
                if ($bin['fill'] >= $state['waste']['threshold'] && $bin['status'] === 'Clear') {
                    $bin['status'] = 'Pending'; $bin['updated_at'] = date(DATE_ATOM);
                    StateEvents::notify($state, 'Farm Waste', $bin['name'] . ' has reached ' . $bin['fill'] . '% capacity.', 'warning');
                    StateEvents::activity($state, 'Collection request created for ' . $bin['name'] . '.', 'waste');
                }
            }
            unset($bin);

            $traffic = &$state['traffic'];
            $traffic['north_south'] = random_int(0, 10); $traffic['east_west'] = random_int(0, 10);
            if ($traffic['auto'] && --$traffic['timer'] <= 0) TrafficManagementService::advance($traffic, $state);
            self::history($traffic, ['phase' => $traffic['phase'], 'north_south' => $traffic['north_south'], 'east_west' => $traffic['east_west']]);
            unset($traffic);

            $lights = &$state['streetlights'];
            $lights['ambient'] = max(0, min(100, $lights['ambient'] + random_int(-6, 6)));
            $lights['motion'] = random_int(1, 3) === 1;
            if ($lights['auto']) {
                $on = $lights['schedule'] === 'always-on' || ($lights['schedule'] === 'sunset-to-sunrise' && $lights['ambient'] < $lights['dark_threshold']);
                foreach ($lights['lights'] as &$lamp) { $lamp['on'] = $on; $lamp['dimmed'] = $on && ! $lights['motion']; }
                unset($lamp);
            }
            $activeLights = count(array_filter($lights['lights'], static fn ($lamp): bool => $lamp['on']));
            $lights['energy_kwh'] = round($lights['energy_kwh'] + $activeLights * ($lights['motion'] ? 0.001 : 0.0005), 4);
            self::history($lights, ['ambient' => $lights['ambient'], 'active' => $activeLights]);
            unset($lights);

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

            $environment = &$state['environment'];
            $environment['temperature'] = round(max(18, min(38, $environment['temperature'] + random_int(-4, 4) / 10)), 1);
            $environment['humidity'] = max(25, min(100, $environment['humidity'] + random_int(-2, 2)));
            self::history($environment, ['temperature' => $environment['temperature'], 'humidity' => $environment['humidity']]);
            unset($environment);

            $greenhouse = &$state['greenhouse'];
            $greenhouse['temperature'] = round(max(18, min(42, $greenhouse['temperature'] + random_int(-5, 5) / 10)), 1);
            $greenhouse['humidity'] = max(25, min(100, $greenhouse['humidity'] + random_int(-2, 2)));
            $greenhouse['light'] = max(0, min(100, $greenhouse['light'] + random_int(-5, 5)));
            $greenhouse['fan'] = $greenhouse['temperature'] >= 30;
            self::history($greenhouse, ['temperature' => $greenhouse['temperature'], 'humidity' => $greenhouse['humidity'], 'light' => $greenhouse['light']]);
            unset($greenhouse);

            $state['last_tick'] = date(DATE_ATOM);
        });

        return $this->state();
    }

    public function command(string $module, string $action, mixed $value = null): array
    {
        $service = match ($module) {
            'parking' => new ParkingService($this->store),
            'flood' => new FloodControlService($this->store),
            'waste' => null,
            'traffic' => new TrafficManagementService($this->store),
            'streetlights' => new StreetlightService($this->store),
            'irrigation' => new IrrigationService($this->store),
            default => null,
        };
        if ($module === 'waste' && $action === 'threshold') {
            $threshold = filter_var($value, FILTER_VALIDATE_INT);
            if ($threshold === false || $threshold < 20 || $threshold > 100) return ['ok' => false, 'error' => 'Collection threshold must be from 20 to 100%.'];
            $this->store->transact(static function (array &$state) use ($threshold): void { $state['waste']['threshold'] = $threshold; StateEvents::activity($state, 'Waste collection threshold updated.', 'waste'); });
            return ['ok' => true];
        }
        if ($service === null) return ['ok' => false, 'error' => 'Unknown facility or action.'];
        if ($module === 'waste') return ['ok' => false, 'error' => 'Use the collection task controls for waste status.'];
        return $service->command($action, $value);
    }

    private static function history(array &$module, array $reading): void
    {
        array_unshift($module['history'], ['time' => date('H:i:s')] + $reading);
        $module['history'] = array_slice($module['history'], 0, 40);
    }
}
