<?php

declare(strict_types=1);

namespace Causette\Storage;

use Database;

final class ChannelDocuments
{
    private const PAGE_SIZE = 40;
    private const LIVE = "FROM attachments a
        JOIN messages m ON m.id = a.message_id AND m.chat_id = a.chat_id
        WHERE a.chat_id = ? AND a.status = 'submitted' AND a.deleted_at IS NULL
          AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP())";

    public static function count(int $chatId): int
    {
        return (int)Database::query('SELECT COUNT(*) ' . self::LIVE, [$chatId])->fetchColumn();
    }

    public static function page(int $chatId, ?int $before): array
    {
        $rows = Database::query(
            'SELECT a.id, a.message_id, a.original_name ' . self::LIVE
            . ($before === null ? '' : ' AND a.id < ?') . ' ORDER BY a.id DESC LIMIT ' . (self::PAGE_SIZE + 1),
            $before === null ? [$chatId] : [$chatId, $before],
        )->fetchAll();
        $hasMore = count($rows) > self::PAGE_SIZE;
        if ($hasMore) {
            array_pop($rows);
        }

        return [
            'documents' => array_map(static fn(object $row): array => [
                'message_id' => (int)$row->message_id,
                'name' => (string)$row->original_name,
            ], $rows),
            'next_before' => $hasMore ? (int)$rows[array_key_last($rows)]->id : null,
            'count' => $before === null ? self::count($chatId) : null,
        ];
    }
}
