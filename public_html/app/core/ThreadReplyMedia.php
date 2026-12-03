<?php

declare(strict_types=1);

namespace Causette\Messaging;

use Attachment;
use Database;
use PDO;

final class ThreadReplyMedia
{
    /** @param list<array> $replies */
    public static function enrich(array $replies, int $viewerId): array
    {
        if ($replies === []) {
            return [];
        }
        $rows = array_map(static fn(array $reply): object => (object) ['id' => $reply['id']], $replies);
        Attachment::attachSubmittedToThreadReplies($rows);
        $reactions = self::reactions(array_column($replies, 'id'), $viewerId);
        foreach ($replies as $index => &$reply) {
            $reply['attachments'] = array_map(self::projectAttachment(...), $rows[$index]->attachments);
            $reply['reactions'] = $reactions[$reply['id']] ?? [];
        }
        return $replies;
    }

    public static function projectAttachment(object $attachment): array
    {
        return [
            'id' => (int)$attachment->id,
            'original_name' => (string)$attachment->original_name,
            'file_extension' => (string)$attachment->file_extension,
            'mime_type' => (string)$attachment->mime_type,
            'file_size' => (int)$attachment->file_size,
            'url' => (string)$attachment->url,
            'is_deleted' => (bool)($attachment->is_deleted ?? false),
            'delete_reason' => $attachment->delete_reason ?? null,
        ];
    }

    /** @param list<int> $attachmentIds */
    public static function matchesAttachments(int $replyId, array $attachmentIds): bool
    {
        $stored = Database::query('SELECT id FROM attachments WHERE thread_reply_id = ? ORDER BY id', [$replyId])
            ->fetchAll(PDO::FETCH_COLUMN);
        sort($attachmentIds, SORT_NUMERIC);
        return array_map('intval', $stored) === $attachmentIds;
    }

    /** @param list<int> $replyIds */
    public static function reactions(array $replyIds, int $viewerId): array
    {
        $placeholders = implode(', ', array_fill(0, count($replyIds), '?'));
        $rows = Database::query("SELECT reply_id, reaction_code, COUNT(*) AS reaction_count,
                   MAX(CASE WHEN user_id = ? THEN 1 ELSE 0 END) AS selected
            FROM thread_reply_reactions WHERE reply_id IN ($placeholders)
            GROUP BY reply_id, reaction_code ORDER BY reaction_code", [$viewerId, ...$replyIds])->fetchAll();
        $reactions = [];
        foreach ($rows as $row) {
            $reactions[(int)$row->reply_id][] = [
                'reaction_code' => (string)$row->reaction_code,
                'count' => (int)$row->reaction_count,
                'reacted_by_current_user' => (bool)$row->selected,
            ];
        }
        return $reactions;
    }

    public static function setReaction(int $replyId, int $viewerId, string $code): void
    {
        if ($code === '') {
            Database::query('DELETE FROM thread_reply_reactions WHERE reply_id = ? AND user_id = ?', [$replyId, $viewerId]);
            return;
        }
        Database::query('INSERT INTO thread_reply_reactions (reply_id, user_id, reaction_code)
            VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE reaction_code = ?', [$replyId, $viewerId, $code, $code]);
    }

    public static function deleteReactions(int $replyId): void
    {
        Database::query('DELETE FROM thread_reply_reactions WHERE reply_id = ?', [$replyId]);
    }
}
