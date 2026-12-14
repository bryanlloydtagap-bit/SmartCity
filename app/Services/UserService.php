<?php

namespace App\Services;

use App\Services\Storage\DatabaseStateStore;

final class UserService
{
    public function __construct(private ?DatabaseStateStore $store = null) { $this->store ??= new DatabaseStateStore(); }

    public function authenticate(string $username, string $password): ?array
    {
        foreach ($this->store->read()['users'] as $user) {
            if (strcasecmp($user['username'], trim($username)) === 0 && $user['active'] && password_verify($password, $user['password'])) {
                unset($user['password']);
                return $user;
            }
        }
        return null;
    }

    public function find(string $id): ?array
    {
        $user = $this->store->read()['users'][$id] ?? null;
        if ($user !== null) unset($user['password']);
        return $user;
    }

    public function all(): array
    {
        $users = $this->store->read()['users'] ?? [];
        return array_map(static function (array $user): array { unset($user['password']); return $user; }, array_values($users));
    }

    public function registerResident(string $username, string $name, string $password): array
    {
        return $this->create($username, $name, $password, 'resident');
    }

    public function create(string $username, string $name, string $password, string $role): array
    {
        if (! in_array($role, ['admin', 'personnel', 'resident'], true)) return ['ok' => false, 'error' => 'Choose a valid role.'];
        return $this->store->transact(static function (array &$state) use ($username, $name, $password, $role): array {
            foreach ($state['users'] as $existing) if (strcasecmp($existing['username'], $username) === 0) return ['ok' => false, 'error' => 'That username is already in use.'];
            $id = 'user-' . bin2hex(random_bytes(5));
            $state['users'][$id] = ['id' => $id, 'username' => $username, 'name' => $name, 'role' => $role, 'department' => $role === 'personnel' ? 'Farm Staff' : 'Community', 'active' => true, 'password' => password_hash($password, PASSWORD_DEFAULT)];
            StateEvents::activity($state, 'Account created for ' . $username . '.', 'users');
            return ['ok' => true, 'user' => ['id' => $id, 'username' => $username, 'name' => $name, 'role' => $role, 'active' => true]];
        });
    }

    public function setActive(string $id, bool $active): array
    {
        return $this->store->transact(static function (array &$state) use ($id, $active): array {
            if (! isset($state['users'][$id])) return ['ok' => false, 'error' => 'User not found.'];
            if (! $active && $state['users'][$id]['role'] === 'admin' && count(array_filter($state['users'], static fn ($user): bool => $user['role'] === 'admin' && $user['active'])) <= 1) return ['ok' => false, 'error' => 'At least one active administrator is required.'];
            $state['users'][$id]['active'] = $active;
            foreach ($state['waste']['bins'] as &$bin) if ($bin['assigned_to'] === $id && ! $active) $bin['assigned_to'] = null;
            unset($bin);
            StateEvents::activity($state, 'Account ' . $state['users'][$id]['username'] . ($active ? ' activated.' : ' deactivated.'), 'users');
            return ['ok' => true];
        });
    }
}
