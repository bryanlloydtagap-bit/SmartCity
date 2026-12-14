<?php

namespace App\Services;

use App\Services\Storage\DatabaseStateStore;

final class NotificationService
{
    public function __construct(private ?DatabaseStateStore $store = null) { $this->store ??= new DatabaseStateStore(); }
    public function all(): array { return $this->store->read()['notifications']; }

    public function forCustomer(string $userId): array
    {
        return array_values(array_filter($this->all(), static fn ($item): bool => ! isset($item['user_id']) || $item['user_id'] === $userId));
    }

    public function markRead(string $id, ?string $role = null, ?string $userId = null): array
    {
        return $this->store->transact(static function (array &$state) use ($id, $role, $userId): array {
            foreach ($state['notifications'] as &$notification) {
                if ($notification['id'] === $id) {
                    if ($role === 'resident' && isset($notification['user_id']) && $notification['user_id'] !== $userId) { unset($notification); return ['ok' => false, 'error' => 'Notification not found.']; }
                    $notification['read'] = true; unset($notification); return ['ok' => true];
                }
            }
            unset($notification);
            return ['ok' => false, 'error' => 'Notification not found.'];
        });
    }

    public function publicAlerts(): array
    {
        return array_values(array_filter($this->all(), static fn ($item): bool => ! isset($item['user_id'])));
    }
}
