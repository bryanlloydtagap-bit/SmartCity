<?php

namespace App\Services;

final class StateEvents
{
    public static function activity(array &$state, string $message, string $category = 'system', ?string $userId = null): void
    {
        $entry = [
            'id' => bin2hex(random_bytes(5)),
            'time' => date(DATE_ATOM),
            'category' => $category,
            'message' => $message,
        ];
        if ($userId !== null) {
            $entry['user_id'] = $userId;
        }
        array_unshift($state['activity'], $entry);
        $state['activity'] = array_slice($state['activity'], 0, 80);
    }

    public static function notify(array &$state, string $category, string $message, string $level = 'info', ?string $userId = null): void
    {
        $notification = [
            'id' => bin2hex(random_bytes(5)),
            'time' => date(DATE_ATOM),
            'category' => $category,
            'message' => $message,
            'level' => $level,
            'read' => false,
        ];
        if ($userId !== null) $notification['user_id'] = $userId;
        array_unshift($state['notifications'], $notification);
        $state['notifications'] = array_slice($state['notifications'], 0, 100);
    }
}
