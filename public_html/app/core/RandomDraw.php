<?php

declare(strict_types=1);

namespace Causette\Messaging;

use Database;
use PDO;

final class RandomDraw
{
    /** @return array{content: string}|array{error: string}|null */
    public static function resolve(string $message, ?int $groupId): ?array
    {
        if (preg_match('~\A/(?:random|hasard)(?:\s+(.*))?\z~isu', $message, $match) !== 1) {
            return null;
        }

        $argument = trim($match[1] ?? '');
        if (in_array(strtolower($argument), ['members', 'membres'], true)) {
            if ($groupId === null) {
                return ['error' => 'random_members_group_only'];
            }
            $choices = Database::query(
                'SELECT u.username FROM chat_members cm JOIN users u ON u.id = cm.user_id
                 WHERE cm.chat_id = ? AND u.is_banned = 0',
                [$groupId],
            )->fetchAll(PDO::FETCH_COLUMN);
            if ($choices === []) {
                return ['error' => 'random_no_members'];
            }
        } else {
            $choices = array_values(array_filter(
                array_map('trim', explode(',', $argument)),
                static fn(string $choice): bool => $choice !== '',
            ));
            if ($choices === []) {
                return ['error' => 'random_usage'];
            }
        }

        return ['content' => '🎲 ' . $choices[random_int(0, count($choices) - 1)]];
    }
}
