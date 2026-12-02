<?php

declare(strict_types=1);

namespace Causette\Messaging;

use Database;

final class ComposerDrafts
{
    public const MAX_LENGTH = 16384;
    public const MAX_REVISION = 2147483647;

    private const MEMBER_SCOPE = 'FROM chat_members cm JOIN chats c ON c.id = cm.chat_id';
    private const ACTIVE_MEMBERSHIP = 'WHERE cm.chat_id = ? AND cm.user_id = ? AND c.deleted_at IS NULL';

    /** @return array{text: string, revision: int}|null */
    public static function get(int $chatId, int $accountId): ?array
    {
        $member = Database::query(
            'SELECT d.text, d.revision ' . self::MEMBER_SCOPE
            . ' LEFT JOIN chat_drafts d ON d.member_id = cm.id ' . self::ACTIVE_MEMBERSHIP,
            [$chatId, $accountId],
        )->fetch();

        return $member ? self::project($member) : null;
    }

    /** @return array{draft: array{text: string, revision: int}, accepted: bool}|null */
    public static function save(int $chatId, int $accountId, string $text, int $revision): ?array
    {
        $connection = Database::getInstance();
        $connection->beginTransaction();
        try {
            // Lock the membership and conversation so revocation cannot interleave with a write.
            $member = Database::query(
                'SELECT cm.id ' . self::MEMBER_SCOPE . ' ' . self::ACTIVE_MEMBERSHIP . ' FOR UPDATE',
                [$chatId, $accountId],
            )->fetchColumn();
            if ($member === false) {
                return null;
            }

            $current = self::project(Database::query(
                'SELECT text, revision FROM chat_drafts WHERE member_id = ?',
                [$member],
            )->fetch() ?: null);
            if ($revision !== $current['revision'] || $revision === self::MAX_REVISION) {
                return ['draft' => $current, 'accepted' => false];
            }

            $next = $revision + 1;
            if ($current['revision'] === 0) {
                Database::query('INSERT INTO chat_drafts (member_id, text, revision) VALUES (?, ?, ?)', [$member, $text, $next]);
            } else {
                Database::query('UPDATE chat_drafts SET text = ?, revision = ? WHERE member_id = ?', [$text, $next, $member]);
            }
            $connection->commit();

            // The row survives a clear and prevents a delayed write from restoring the text.
            return ['draft' => ['text' => $text, 'revision' => $next], 'accepted' => true];
        } finally {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        }
    }

    private static function project(?object $row): array
    {
        return ['text' => (string)($row->text ?? ''), 'revision' => (int)($row->revision ?? 0)];
    }
}
