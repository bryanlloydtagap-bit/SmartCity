<?php

namespace App\Services;

use App\Services\Storage\JsonStateStore;

final class StreetlightService
{
    public function __construct(private ?JsonStateStore $store = null) { $this->store ??= new JsonStateStore(); }
    public function state(): array { return $this->store->read()['streetlights']; }

    public function command(string $action, mixed $value = null): array
    {
        return $this->store->transact(static function (array &$state) use ($action, $value): array {
            $lights = &$state['streetlights'];
            if ($action === 'auto' && is_bool($value)) $lights['auto'] = $value;
            elseif ($action === 'threshold') {
                $threshold = filter_var($value, FILTER_VALIDATE_INT);
                if ($threshold === false || $threshold < 0 || $threshold > 100) return ['ok' => false, 'error' => 'Darkness threshold must be from 0 to 100%.'];
                $lights['dark_threshold'] = $threshold;
            } elseif ($action === 'schedule' && in_array($value, ['sunset-to-sunrise', 'always-on', 'manual'], true)) {
                $lights['schedule'] = $value;
                if ($value === 'manual') $lights['auto'] = false;
                else $lights['auto'] = true;
            } elseif ($action === 'manual' && is_array($value) && isset($lights['lights'][$value['id'] ?? ''])) {
                $lights['auto'] = false;
                $lights['lights'][$value['id']]['on'] = (bool) ($value['on'] ?? false);
                $lights['lights'][$value['id']]['dimmed'] = false;
            } else return ['ok' => false, 'error' => 'Unsupported streetlight command.'];
            StateEvents::activity($state, 'Streetlight settings updated.', 'streetlights');
            unset($lights);
            return ['ok' => true];
        });
    }
}
