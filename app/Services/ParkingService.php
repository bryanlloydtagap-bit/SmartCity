<?php

namespace App\Services;

use App\Services\Storage\JsonStateStore;

final class ParkingService
{
    public function __construct(private ?JsonStateStore $store = null)
    {
        $this->store ??= new JsonStateStore();
    }

    public function state(): array
    {
        return $this->store->read()['parking'];
    }

    public function publicState(): array
    {
        $parking = $this->state();
        return ['slots' => $parking['slots'], 'available' => count(array_filter($parking['slots'], static fn ($slot): bool => $slot['status'] === 'available'))];
    }

    public function reserve(int $slotNumber, string $userId, string $plate): array
    {
        return $this->store->transact(static function (array &$state) use ($slotNumber, $userId, $plate): array {
            $key = (string) $slotNumber;
            if (! isset($state['parking']['slots'][$key]) || $state['parking']['slots'][$key]['status'] !== 'available') {
                return ['ok' => false, 'error' => 'That parking space is no longer available. Please choose another.'];
            }

            $id = bin2hex(random_bytes(5));
            $code = 'SC-' . strtoupper(bin2hex(random_bytes(5)));
            $reservation = ['id' => $id, 'code' => $code, 'slot' => $slotNumber, 'user_id' => $userId, 'plate' => strtoupper($plate), 'status' => 'Reserved', 'created_at' => date(DATE_ATOM), 'verified_at' => null];
            $state['parking']['slots'][$key]['status'] = 'reserved';
            $state['parking']['slots'][$key]['reservation_id'] = $id;
            $state['parking']['reservations'][$id] = $reservation;
            StateEvents::activity($state, "Parking space P{$slotNumber} reserved.", 'parking');
            StateEvents::notify($state, 'Parking', "Space P{$slotNumber} reserved. Confirmation: {$code}.", 'success');
            return ['ok' => true, 'reservation' => $reservation];
        });
    }

    public function verify(string $code, string $actorId, string $role): array
    {
        return $this->store->transact(static function (array &$state) use ($code, $actorId, $role): array {
            foreach ($state['parking']['reservations'] as &$reservation) {
                if (strcasecmp($reservation['code'], trim($code)) !== 0 || $reservation['status'] !== 'Reserved') {
                    continue;
                }
                if ($role === 'resident' && $reservation['user_id'] !== $actorId) {
                    return ['ok' => false, 'error' => 'That confirmation belongs to another account.'];
                }
                $reservation['status'] = 'Verified';
                $reservation['verified_at'] = date(DATE_ATOM);
                $state['parking']['barrier'] = 'open';
                StateEvents::activity($state, 'Reservation verified; barrier opened.', 'parking');
                unset($reservation);
                return ['ok' => true, 'message' => 'Reservation verified. The simulated barrier is open.'];
            }
            unset($reservation);
            return ['ok' => false, 'error' => 'Confirmation not found or already used.'];
        });
    }

    public function release(string $id): array
    {
        return $this->store->transact(static function (array &$state) use ($id): array {
            if (! isset($state['parking']['reservations'][$id])) {
                return ['ok' => false, 'error' => 'Reservation not found.'];
            }
            $reservation = &$state['parking']['reservations'][$id];
            $reservation['status'] = 'Released';
            $slot = (string) $reservation['slot'];
            $state['parking']['slots'][$slot]['status'] = 'available';
            $state['parking']['slots'][$slot]['reservation_id'] = null;
            $state['parking']['barrier'] = 'closed';
            StateEvents::activity($state, "Reservation for P{$slot} released.", 'parking');
            unset($reservation);
            return ['ok' => true];
        });
    }

    public function command(string $action, mixed $value = null): array
    {
        if ($action !== 'barrier' || ! in_array($value, ['open', 'closed'], true)) {
            return ['ok' => false, 'error' => 'Unsupported parking command.'];
        }
        $this->store->transact(static function (array &$state) use ($value): void {
            $state['parking']['barrier'] = $value;
            StateEvents::activity($state, 'Parking barrier manually ' . $value . '.', 'parking');
        });
        return ['ok' => true];
    }
}
