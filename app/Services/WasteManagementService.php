<?php

namespace App\Services;

use App\Services\Storage\DatabaseStateStore;

final class WasteManagementService
{
    private const STATUSES = ['Pending', 'Assigned', 'In Progress', 'Collected'];
    public function __construct(private ?DatabaseStateStore $store = null) { $this->store ??= new DatabaseStateStore(); }
    public function state(): array { return $this->store->read()['waste']; }

    public function assign(string $binId, ?string $userId): array
    {
        return $this->store->transact(static function (array &$state) use ($binId, $userId): array {
            if (! isset($state['waste']['bins'][$binId])) return ['ok' => false, 'error' => 'Bin not found.'];
            if ($userId !== null) {
                $user = $state['users'][$userId] ?? null;
                if ($user === null || ! $user['active'] || $user['role'] !== 'personnel' || $user['department'] !== 'Farm Waste') return ['ok' => false, 'error' => 'Choose an active waste management officer.'];
            }
            $bin = &$state['waste']['bins'][$binId];
            if (in_array($bin['status'], ['Clear', 'Collected'], true)) return ['ok' => false, 'error' => 'A collection request must be open before assigning it.'];
            $bin['assigned_to'] = $userId;
            $bin['status'] = $userId === null ? 'Pending' : 'Assigned';
            $bin['updated_at'] = date(DATE_ATOM);
            $assignee = $userId === null ? 'Unassigned' : $state['users'][$userId]['name'];
            StateEvents::activity($state, $bin['name'] . ' assigned to ' . $assignee . '.', 'waste');
            unset($bin);
            return ['ok' => true];
        });
    }

    public function updateStatus(string $binId, string $status, string $actorId, string $role): array
    {
        if (! in_array($status, self::STATUSES, true)) return ['ok' => false, 'error' => 'Choose a valid collection status.'];
        return $this->store->transact(static function (array &$state) use ($binId, $status, $actorId, $role): array {
            if (! isset($state['waste']['bins'][$binId])) return ['ok' => false, 'error' => 'Bin not found.'];
            $bin = &$state['waste']['bins'][$binId];
            if ($role === 'personnel' && $bin['assigned_to'] !== $actorId) return ['ok' => false, 'error' => 'This collection task is assigned to another officer.'];
            if ($status === 'Collected') { $bin['fill'] = 0; $bin['status'] = 'Clear'; }
            else { $bin['status'] = $status; }
            $bin['updated_at'] = date(DATE_ATOM);
            // Keep the relational bin ID in history so it matches
            // waste_collection_history.bin_id (the display name can change).
            $state['waste']['history'][] = ['bin' => $binId, 'status' => $status, 'time' => $bin['updated_at'], 'user_id' => $actorId];
            StateEvents::activity($state, $bin['name'] . ' collection marked ' . $status . '.', 'waste');
            if ($status === 'Collected') StateEvents::notify($state, 'Waste', $bin['name'] . ' was collected.', 'success');
            unset($bin);
            return ['ok' => true];
        });
    }
}
