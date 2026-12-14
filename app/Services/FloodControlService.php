<?php

namespace App\Services;

use App\Services\Storage\DatabaseStateStore;

final class FloodControlService
{
    public function __construct(private ?DatabaseStateStore $store = null) { $this->store ??= new DatabaseStateStore(); }
    public function state(): array { return $this->store->read()['flood']; }

    public function command(string $action, mixed $value = null): array
    {
        return $this->store->transact(static function (array &$state) use ($action, $value): array {
            $flood = &$state['flood'];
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
                $flood['pump'] = $value; $flood['auto'] = false;
                StateEvents::notify($state, 'Water Resources', 'Water pump manually ' . ($value ? 'started.' : 'stopped.'), 'warning');
            } else {
                return ['ok' => false, 'error' => 'Unsupported flood control command.'];
            }
            StateEvents::activity($state, 'Flood control settings updated.', 'flood');
            unset($flood);
            return ['ok' => true];
        });
    }
}
