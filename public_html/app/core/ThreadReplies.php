<?php

declare(strict_types=1);

namespace Causette\Messaging;

use Causette\Localization\Locale;
use Chat;
use Database;
use User;

final class ThreadReplies
{
    public const PAGE_SIZE = 40;
    public const MAX_LENGTH = 4096;

    public const MEMBER_ROOTS_SQL = 'FROM messages root
        JOIN chats c ON c.id = root.chat_id AND c.deleted_at IS NULL
        JOIN chat_members cm ON cm.chat_id = root.chat_id AND cm.user_id = ?
        JOIN users root_author ON root_author.id = root.user_id';

    public static function root(int $id, int $accountId, bool $lock = false): ?object
    {
        $root = Database::query(
            'SELECT root.id, root.chat_id, root.content, root.created_at, root.bot_name,
                    root_author.username, root_author.email, c.type, c.chat_number, cm.is_muted '
                . self::MEMBER_ROOTS_SQL . ' WHERE root.id = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$accountId, $id],
        )->fetch();
        return $root ?: null;
    }

    /**
     * @param non-empty-list<int> $rootIds
     * @return list<int>
     */
    public static function readableRootIds(int $accountId, array $rootIds): array
    {
        $placeholders = implode(', ', array_fill(0, count($rootIds), '?'));
        return array_map('intval', Database::query(
            'SELECT root.id ' . self::MEMBER_ROOTS_SQL . " WHERE root.id IN ($placeholders)",
            [$accountId, ...$rootIds],
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    public static function page(int $rootId, ?int $before, ?int $after, ?int $reply = null, ?callable $project = null): ?array
    {
        $cutoff = match (true) {
            $reply !== null => ' AND r.id <= ?',
            $after !== null => ' AND r.id > ?',
            $before !== null => ' AND r.id < ?',
            default => '',
        };
        $direction = $after !== null ? 'ASC' : 'DESC';
        $cursor = $reply ?? $after ?? $before;
        $limit = self::PAGE_SIZE + 1;
        $rows = Database::query(
            self::replySelect() . " WHERE r.root_id = ? AND r.deleted_at IS NULL$cutoff ORDER BY r.id $direction LIMIT $limit",
            $cursor === null ? [$rootId] : [$rootId, $cursor],
        )->fetchAll();
        if ($reply !== null && (int)($rows[0]->id ?? 0) !== $reply) {
            return null;
        }
        $hasExtra = count($rows) > self::PAGE_SIZE;
        if ($hasExtra) {
            array_pop($rows);
        }
        return ['replies' => array_map($project ?? self::project(...), $after !== null ? $rows : array_reverse($rows)),
            'has_older' => $after === null && $hasExtra];
    }

    /** @param list<int> $ids */
    public static function refresh(int $rootId, array $ids, callable $project): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $rows = Database::query(
            self::replySelect() . " WHERE r.root_id = ? AND r.deleted_at IS NULL AND r.id IN ($placeholders)",
            [$rootId, ...$ids],
        )->fetchAll();
        return array_map($project, $rows);
    }

    public static function find(int $rootId, int $replyId): ?object
    {
        $row = Database::query(self::replySelect() . ' WHERE r.root_id = ? AND r.id = ?', [$rootId, $replyId])->fetch();
        return $row ?: null;
    }

    public static function hasAttachments(int $replyId): bool
    {
        return Database::query(
            "SELECT 1 FROM attachments WHERE thread_reply_id = ? AND status = 'submitted' AND deleted_at IS NULL
             AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP) LIMIT 1",
            [$replyId],
        )->fetchColumn() !== false;
    }

    public static function edit(object $reply, string $content): void
    {
        if ($content === $reply->content) {
            return;
        }
        Database::query(
            'UPDATE thread_replies SET content = ?, edited_at = NOW(), original_content_digest = ? WHERE id = ?',
            [$content, $reply->original_content_digest ?? hash('sha256', $reply->content), (int)$reply->id],
        );
    }

    public static function delete(int $replyId): void
    {
        // Keep the send key so a delayed retry cannot recreate a deleted reply.
        Database::query(
            "UPDATE thread_replies SET content = '', deleted_at = NOW(), original_content_digest = NULL WHERE id = ?",
            [$replyId],
        );
    }

    /** @param list<object> $messages */
    public static function attachCounts(array $messages): void
    {
        if ($messages === []) {
            return;
        }
        $ids = array_column($messages, 'id');
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $counts = Database::query("SELECT root_id, COUNT(*) FROM thread_replies WHERE root_id IN ($placeholders) AND deleted_at IS NULL GROUP BY root_id", $ids)
            ->fetchAll(\PDO::FETCH_KEY_PAIR);
        foreach ($messages as $message) {
            $message->thread_replies = (int)($counts[$message->id] ?? 0);
        }
    }

    public static function reply(int $rootId, int $accountId, string $key, string $content): ?array
    {
        $select = self::replySelect() . ' WHERE r.root_id = ? AND r.user_id = ? AND r.client_key = ?';
        $parameters = [$rootId, $accountId, $key];
        $row = Database::query($select, $parameters)->fetch();
        if ($row) {
            $matches = $row->original_content_digest !== null
                ? hash_equals($row->original_content_digest, hash('sha256', $content))
                : $row->content === $content;
            return $row->deleted_at === null && $matches ? ['reply' => self::project($row), 'created' => false] : null;
        }
        Database::query('INSERT INTO thread_replies (root_id, user_id, client_key, content) VALUES (?, ?, ?, ?)',
            [...$parameters, $content]);
        return ['reply' => self::project(Database::query($select, $parameters)->fetch()), 'created' => true];
    }

    public static function following(int $rootId, int $accountId): bool
    {
        return Database::query('SELECT 1 FROM thread_followers WHERE root_id = ? AND user_id = ?', [$rootId, $accountId])->fetchColumn() !== false;
    }

    public static function followedPage(int $accountId, ?int $before): array
    {
        $pageSize = 20;
        $limit = $pageSize + 1;
        $cursor = $before === null ? '' : ' WHERE tf.root_id < ?';
        $parameters = [$accountId];
        if ($before !== null) {
            $parameters[] = $before;
        }

        $rows = Database::query(
            'SELECT root.id, root.content, root.created_at, root.bot_name, root_author.username, root_author.email,
                    c.chat_number, c.title, c.type,
                    CASE WHEN c.type = \'group\' THEN NULL ELSE (
                        SELECT peer.username
                        FROM chat_members other_member JOIN users peer ON peer.id = other_member.user_id
                        WHERE other_member.chat_id = c.id AND other_member.user_id <> cm.user_id
                        ORDER BY other_member.joined_at, other_member.user_id LIMIT 1
                    ) END AS peer_name '
                . self::MEMBER_ROOTS_SQL
                . " JOIN thread_followers tf ON tf.root_id = root.id AND tf.user_id = cm.user_id
                    $cursor ORDER BY tf.root_id DESC LIMIT $limit",
            $parameters,
        )->fetchAll();

        $hasOlder = count($rows) > $pageSize;
        if ($hasOlder) {
            array_pop($rows);
        }
        $locale = Locale::current();
        $threads = [];
        foreach ($rows as $row) {
            $root = self::project($row);
            $number = User::formatUserNumber($row->chat_number);
            $chat = Chat::isGroupType($row->type)
                ? (trim((string)$row->title) ?: $locale->text('ui.group_unnamed'))
                : (trim((string)$row->peer_name) ?: $locale->text('ui.personal_chat_number', ['number' => $number]));
            $preview = preg_replace('/@\[(\d{16})\|([a-z][a-z0-9]{3,31})\]/i', '@$2', $root['content']);
            $threads[] = [
                'id' => $root['id'],
                'author' => $root['author'],
                'preview' => mb_strimwidth(trim($preview), 0, 200, '…', 'UTF-8'),
                'createdAt' => $root['created_at'],
                'chat' => $chat,
                'path' => '/c/' . rawurlencode($number) . '?thread=' . $root['id'],
            ];
        }
        return [
            'threads' => $threads,
            'olderCursor' => $hasOlder ? $threads[array_key_last($threads)]['id'] : null,
        ];
    }

    public static function follow(int $rootId, int $accountId, bool $following): void
    {
        $sql = $following
            ? 'INSERT INTO thread_followers (root_id, user_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE user_id = user_id'
            : 'DELETE FROM thread_followers WHERE root_id = ? AND user_id = ?';
        Database::query($sql, [$rootId, $accountId]);
    }

    /** @return list<int> */
    public static function followers(int $rootId, int $author): array
    {
        return array_map('intval', Database::query('SELECT tf.user_id FROM thread_followers tf
            JOIN messages m ON m.id = tf.root_id JOIN chats c ON c.id = m.chat_id
            JOIN chat_members cm ON cm.chat_id = m.chat_id AND cm.user_id = tf.user_id
            JOIN users follower ON follower.id = tf.user_id AND follower.is_banned = 0
            WHERE tf.root_id = ? AND tf.user_id <> ? AND c.deleted_at IS NULL', [$rootId, $author])->fetchAll(\PDO::FETCH_COLUMN));
    }

    public static function project(object $row): array
    {
        return [
            'id' => (int)$row->id,
            'author' => !empty($row->bot_name) ? (string)$row->bot_name : User::decorateDeletedRetainedUsername($row->username, $row->email),
            'content' => (string)$row->content,
            'created_at' => (string)$row->created_at,
        ];
    }

    private static function replySelect(): string
    {
        return 'SELECT r.id, r.user_id, r.content, r.created_at, r.edited_at, r.deleted_at, r.original_content_digest, u.username, u.email
                FROM thread_replies r JOIN users u ON u.id = r.user_id';
    }
}
