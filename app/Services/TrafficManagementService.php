<?php

namespace App\Services;

use App\Services\Storage\JsonStateStore;

final class TrafficManagementService
{
    public function __construct(private ?JsonStateStore $store = null) { $this->store ??= new JsonStateStore(); }
    public function state(): array { return $this->store->read()['traffic']; }

    public function command(string $action, mixed $value = null): array
    {
        return $this->store->transact(static function (array &$state) use ($action, $value): array {
            $traffic = &$state['traffic'];
            if ($action === 'auto' && is_bool($value)) $traffic['auto'] = $value;
            elseif ($action === 'next') { $traffic['auto'] = false; self::advance($traffic, $state); }
            elseif ($action === 'pedestrian') { $traffic['pedestrian_waiting'] = true; StateEvents::notify($state, 'Traffic', 'A pedestrian crossing was requested.', 'info'); }
            elseif ($action === 'timing' && is_array($value)) {
                $base = filter_var($value['base_seconds'] ?? null, FILTER_VALIDATE_INT);
                if ($base === false || $base < 3 || $base > 60) return ['ok' => false, 'error' => 'Green phase timing must be from 3 to 60 seconds.'];
                $traffic['base_seconds'] = $base; $traffic['timer'] = $base;
            } else return ['ok' => false, 'error' => 'Unsupported traffic command.'];
            StateEvents::activity($state, 'Traffic signal controls updated.', 'traffic');
            unset($traffic);
            return ['ok' => true];
        });
    }

    public static function advance(array &$traffic, array &$state): void
    {
        $sequence = ['NS_G' => 'NS_Y', 'NS_Y' => 'EW_G', 'EW_G' => 'EW_Y', 'EW_Y' => 'NS_G'];
        $traffic['phase'] = $sequence[$traffic['phase']] ?? 'NS_G';
        $yellow = str_ends_with($traffic['phase'], '_Y');
        $traffic['timer'] = $yellow ? 2 : max(3, $traffic['base_seconds'] + intdiv($traffic[str_starts_with($traffic['phase'], 'NS') ? 'north_south' : 'east_west'], 2));
        if ($traffic['pedestrian_waiting'] && $yellow) {
            $traffic['pedestrian_waiting'] = false;
            StateEvents::notify($state, 'Traffic', 'Pedestrian crossing phase is active.', 'success');
        }
    }
}
