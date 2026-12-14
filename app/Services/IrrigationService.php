<?php

namespace App\Services;

use App\Services\Storage\DatabaseStateStore;

final class IrrigationService
{
    public function __construct(private ?DatabaseStateStore $store = null) { $this->store ??= new DatabaseStateStore(); }
    public function state(): array { return $this->store->read()['irrigation']; }

    public function command(string $action, mixed $value = null): array
    {
        return $this->store->transact(static function (array &$state) use ($action, $value): array {
            $irrigation = &$state['irrigation'];
            if ($action === 'auto' && is_bool($value)) $irrigation['auto'] = $value;
            elseif ($action === 'pump' && is_bool($value)) { $irrigation['pump'] = $value; $irrigation['auto'] = false; }
            elseif ($action === 'thresholds' && is_array($value)) {
                $minimum = filter_var($value['minimum'] ?? null, FILTER_VALIDATE_INT);
                $stop = filter_var($value['stop_at'] ?? null, FILTER_VALIDATE_INT);
                if ($minimum === false || $stop === false || $minimum < 1 || $minimum >= $stop || $stop > 100) return ['ok' => false, 'error' => 'Set the minimum below the stop level, within 1–100%.'];
                $irrigation['minimum'] = $minimum; $irrigation['stop_at'] = $stop;
            } else return ['ok' => false, 'error' => 'Unsupported irrigation command.'];
            StateEvents::activity($state, 'Irrigation settings updated.', 'irrigation');
            unset($irrigation);
            return ['ok' => true];
        });
    }
}
