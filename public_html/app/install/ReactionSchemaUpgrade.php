<?php

declare(strict_types=1);

namespace Causette\Installation;

use Causette\Chat\ReactionCatalog;
use Database;
use PDO;
use RuntimeException;
use Setting;
use Throwable;

require_once __DIR__ . '/../core/ReactionCatalog.php';
require_once __DIR__ . '/InstallDatabase.php';

final class ReactionSchemaUpgrade
{
    public const TARGET = '1.0.4';
    public const API_LIMIT_TARGET = '1.0.5';
    public const GROUP_NOTIFICATIONS_TARGET = '1.0.6';
    public const OPENMOJI_TARGET = '1.0.7';
    public const THREADS_TARGET = '1.0.8';
    public const DRAFTS_TARGET = '1.0.9';
    public const DOCUMENTS_TARGET = '1.0.10';
    public const DOCUMENT_FOLDERS_TARGET = '1.0.11';
    public const TARGETS = [self::TARGET, self::API_LIMIT_TARGET, self::GROUP_NOTIFICATIONS_TARGET, self::OPENMOJI_TARGET,
        self::THREADS_TARGET, self::DRAFTS_TARGET, self::DOCUMENTS_TARGET, self::DOCUMENT_FOLDERS_TARGET];
    public const PROGRESS_KEY = 'reaction_schema_upgrade_104';
    private const ORIGINAL_NOTIFICATION_TYPES = "'message','call','friend_request','friend_request_accepted','report','poke'";
    private const GROUP_NOTIFICATION_TYPES = "'group_join_request','group_join_approved','group_join_denied'";
    private const TABLES = [
        'message_reactions' => 'chk_message_reactions_code',
        'post_reactions' => 'chk_post_reactions_code',
    ];

    public static function apply(string $expectedVersion, string $targetVersion = self::TARGET): bool
    {
        $connection = Database::getInstance();
        $database = (string)$connection->query('SELECT DATABASE()')->fetchColumn();
        $lock = 'causette:schema:' . substr(hash('sha256', strtolower($database)), 0, 40);
        if ($database === '' || (string)Database::query('SELECT GET_LOCK(?, 0)', [$lock])->fetchColumn() !== '1') {
            return false;
        }

        $previousTimeout = null;
        try {
            if (Setting::get('database_version') !== $expectedVersion) {
                return false;
            }
            $previousTimeout = (int)$connection->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn();
            $connection->exec('SET SESSION lock_wait_timeout = 5');
            $usesOpenMoji = version_compare($targetVersion, self::OPENMOJI_TARGET, '>=');
            if (version_compare($expectedVersion, self::TARGET, '<')) {
                $server = (string)$connection->query('SELECT VERSION()')->fetchColumn();
                $drop = stripos($server, 'MariaDB') === false ? 'DROP CHECK' : 'DROP CONSTRAINT';
                $step = 0;
                foreach (self::TABLES as $table => $oldCheck) {
                    self::applyTable($connection, $table, $oldCheck, $drop, $usesOpenMoji);
                    Setting::set(self::PROGRESS_KEY, (string)++$step);
                }
            }

            if (version_compare($targetVersion, self::API_LIMIT_TARGET, '>=')) {
                self::installApiLimits($connection);
            }
            if (version_compare($targetVersion, self::GROUP_NOTIFICATIONS_TARGET, '>=')) {
                self::installGroupNotificationTypes($connection);
            }
            if ($usesOpenMoji && version_compare($expectedVersion, self::OPENMOJI_TARGET, '<')) {
                self::installOpenMojiCodes($connection);
            }
            if (version_compare($targetVersion, self::THREADS_TARGET, '>=')
                && version_compare($expectedVersion, self::THREADS_TARGET, '<')) {
                self::installThreadReplies($connection);
            }
            if (version_compare($targetVersion, self::DRAFTS_TARGET, '>=')
                && version_compare($expectedVersion, self::DRAFTS_TARGET, '<')) {
                self::installComposerDrafts($connection);
            }

            if ($targetVersion === self::DOCUMENTS_TARGET) {
                self::installLegacyDocuments($connection);
            } elseif (version_compare($targetVersion, self::DOCUMENT_FOLDERS_TARGET, '>=')
                && version_compare($expectedVersion, self::DOCUMENT_FOLDERS_TARGET, '<')) {
                self::installDocumentFolders($connection);
            }

            return Setting::advanceDatabaseVersion($expectedVersion, $targetVersion);
        } finally {
            try {
                if ($previousTimeout !== null) {
                    $connection->exec('SET SESSION lock_wait_timeout = ' . $previousTimeout);
                }
            } finally {
                try {
                    Database::query('SELECT RELEASE_LOCK(?)', [$lock]);
                } catch (Throwable) {
                    // A closed connection releases its advisory lock.
                }
            }
        }
    }

    private static function installLegacyDocuments(PDO $connection): void
    {
        $connection->exec('CREATE TABLE IF NOT EXISTS documents (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
            owner_id INT NULL,
            original_name VARCHAR(255) NOT NULL,
            file_extension VARCHAR(8) NOT NULL,
            file_size BIGINT UNSIGNED NOT NULL,
            allow_member_delete TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            expires_at TIMESTAMP NULL,
            deleted_at TIMESTAMP NULL,
            CONSTRAINT fk_documents_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
            KEY idx_documents_cleanup (deleted_at, expires_at)
        ) ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        self::verifyDocuments($connection);
    }

    private static function installDocumentFolders(PDO $connection): void
    {
        [$tables] = InstallDatabase::schema();
        $connection->exec($tables['document_folders']);
        $folderShape = $connection->query("SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_KEY, EXTRA,
                CASE WHEN COLUMN_TYPE LIKE '% unsigned' THEN 'unsigned' ELSE '' END, COLLATION_NAME, CHARACTER_MAXIMUM_LENGTH
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_folders'
            ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM);
        $folderShape = array_map(static function (array $column): array {
            $column[7] = $column[7] === null ? null : (int)$column[7];
            return $column;
        }, $folderShape);
        $folderEngine = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'document_folders'")->fetchColumn();
        if ($folderEngine !== 'InnoDB' || $folderShape !== [
            ['id', 'int', 'NO', 'PRI', 'auto_increment', 'unsigned', null, null],
            ['owner_id', 'int', 'YES', 'MUL', '', '', null, null],
            ['name', 'varchar', 'NO', 'UNI', '', '', 'utf8mb4_unicode_ci', 100],
        ] || self::documentIndex('document_folders', 'PRIMARY', 0) !== ['id']
            || self::documentIndex('document_folders', 'uniq_document_folders_name', 0) !== ['name']
            || self::documentReference('document_folders', 'fk_document_folders_owner') !== [['owner_id', 'users', 'id', 'SET NULL']]
        ) {
            throw new RuntimeException('The document folders table is incomplete.');
        }

        $connection->exec($tables['documents']);
        self::verifyDocuments($connection);
        $columns = static fn(): array => $connection->query("SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE,
                CASE WHEN COLUMN_TYPE LIKE '% unsigned' THEN 'unsigned' ELSE '' END,
                CASE WHEN COLUMN_DEFAULT IS NULL OR COLUMN_DEFAULT = 'NULL' THEN NULL ELSE COLUMN_DEFAULT END
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'documents'
                AND COLUMN_NAME IN ('folder_id', 'content_verified') ORDER BY COLUMN_NAME")->fetchAll(PDO::FETCH_NUM);
        if ($columns() === []) {
            $connection->exec('ALTER TABLE documents
                ADD COLUMN folder_id INT UNSIGNED NULL DEFAULT NULL,
                ADD COLUMN content_verified TINYINT(1) NOT NULL DEFAULT 1,
                ADD KEY idx_documents_folder (folder_id, created_at, id),
                ADD CONSTRAINT fk_documents_folder FOREIGN KEY (folder_id) REFERENCES document_folders(id) ON DELETE SET NULL');
        }
        if ($columns() !== [['content_verified', 'tinyint', 'NO', '', '1'], ['folder_id', 'int', 'YES', 'unsigned', null]]
            || self::documentIndex('documents', 'idx_documents_folder', 1) !== ['folder_id', 'created_at', 'id']
            || self::documentReference('documents', 'fk_documents_folder') !== [['folder_id', 'document_folders', 'id', 'SET NULL']]
        ) {
            throw new RuntimeException('The document folders migration is incomplete.');
        }
    }

    private static function documentIndex(string $table, string $index, int $nonUnique): array
    {
        return Database::query('SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? AND NON_UNIQUE = ? AND SUB_PART IS NULL
            ORDER BY SEQ_IN_INDEX', [$table, $index, $nonUnique])->fetchAll(PDO::FETCH_COLUMN);
    }

    private static function documentReference(string $table, string $constraint): array
    {
        return Database::query('SELECT kcu.COLUMN_NAME, kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE
            FROM information_schema.REFERENTIAL_CONSTRAINTS rc JOIN information_schema.KEY_COLUMN_USAGE kcu
            ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND kcu.TABLE_NAME = rc.TABLE_NAME
            WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = ? AND rc.CONSTRAINT_NAME = ?
                AND kcu.REFERENCED_TABLE_SCHEMA = DATABASE() ORDER BY kcu.ORDINAL_POSITION', [$table, $constraint])->fetchAll(PDO::FETCH_NUM);
    }

    private static function verifyDocuments(PDO $connection): void
    {
        $engine = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'documents'")->fetchColumn();
        $columns = $connection->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_KEY
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'documents'
                AND COLUMN_NAME NOT IN ('folder_id', 'content_verified') ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM);
        $reference = $connection->query("SELECT kcu.REFERENCED_TABLE_NAME, kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE
            FROM information_schema.REFERENTIAL_CONSTRAINTS rc JOIN information_schema.KEY_COLUMN_USAGE kcu
            ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND kcu.TABLE_NAME = rc.TABLE_NAME
            WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = 'documents'
              AND kcu.COLUMN_NAME = 'owner_id' AND kcu.REFERENCED_TABLE_SCHEMA = DATABASE()")->fetchAll(PDO::FETCH_NUM);
        $types = array_map(static fn(array $column): array => [
            $column[0], preg_replace('/^(int|bigint|tinyint)\(\d+\)/', '$1', $column[1]), $column[2], $column[3],
        ], $columns);
        if ($engine !== 'InnoDB' || $reference !== [['users', 'id', 'SET NULL']] || $types !== [
            ['id', 'char(32)', 'NO', 'PRI'], ['owner_id', 'int', 'YES', 'MUL'], ['original_name', 'varchar(255)', 'NO', ''],
            ['file_extension', 'varchar(8)', 'NO', ''], ['file_size', 'bigint unsigned', 'NO', ''],
            ['allow_member_delete', 'tinyint', 'NO', ''], ['created_at', 'timestamp', 'NO', ''],
            ['expires_at', 'timestamp', 'YES', ''], ['deleted_at', 'timestamp', 'YES', 'MUL'],
        ]) {
            throw new RuntimeException('The documents table is incomplete.');
        }
    }

    private static function installComposerDrafts(PDO $connection): void
    {
        [$tables] = InstallDatabase::schema();
        $connection->exec($tables['chat_drafts']);
        $engine = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_drafts'")->fetchColumn();
        $columns = $connection->query("SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, CHARACTER_SET_NAME,
                CASE WHEN COLUMN_TYPE LIKE '% unsigned' THEN 'unsigned' ELSE '' END
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_drafts' ORDER BY ORDINAL_POSITION")
            ->fetchAll(PDO::FETCH_NUM);
        $key = $connection->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_drafts' AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX")
            ->fetchAll(PDO::FETCH_COLUMN);
        $reference = $connection->query("SELECT CASE WHEN kcu.REFERENCED_TABLE_SCHEMA = DATABASE() THEN rc.REFERENCED_TABLE_NAME END,
                kcu.COLUMN_NAME, kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE
            FROM information_schema.REFERENTIAL_CONSTRAINTS rc JOIN information_schema.KEY_COLUMN_USAGE kcu
            ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND kcu.TABLE_NAME = rc.TABLE_NAME
            WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = 'chat_drafts'")->fetchAll(PDO::FETCH_NUM);
        if ($engine !== 'InnoDB' || $key !== ['member_id'] || $columns !== [
            ['member_id', 'int', 'NO', null, ''], ['text', 'mediumtext', 'NO', 'utf8mb4', ''],
            ['revision', 'int', 'NO', null, 'unsigned'],
        ] || $reference !== [['chat_members', 'member_id', 'id', 'CASCADE']]) {
            throw new RuntimeException('The composer drafts table is incomplete.');
        }
    }

    private static function installThreadReplies(PDO $connection): void
    {
        [$tables] = InstallDatabase::schema();
        $connection->exec($tables['thread_replies']);
        $connection->exec($tables['thread_followers']);
        $engine = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'thread_replies'")->fetchColumn();
        $indexes = $connection->query("SELECT INDEX_NAME, COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'thread_replies'
                AND INDEX_NAME IN ('uniq_thread_reply_request', 'idx_thread_reply_page') ORDER BY INDEX_NAME, SEQ_IN_INDEX")
            ->fetchAll(PDO::FETCH_NUM);
        $references = static fn(string $table): array => Database::query("SELECT rc.REFERENCED_TABLE_NAME, kcu.COLUMN_NAME, kcu.REFERENCED_COLUMN_NAME, rc.DELETE_RULE
            FROM information_schema.REFERENTIAL_CONSTRAINTS rc JOIN information_schema.KEY_COLUMN_USAGE kcu
            ON kcu.CONSTRAINT_SCHEMA = rc.CONSTRAINT_SCHEMA AND kcu.CONSTRAINT_NAME = rc.CONSTRAINT_NAME AND kcu.TABLE_NAME = rc.TABLE_NAME
            WHERE rc.CONSTRAINT_SCHEMA = DATABASE() AND rc.TABLE_NAME = ? ORDER BY rc.REFERENCED_TABLE_NAME", [$table])
            ->fetchAll(PDO::FETCH_NUM);
        $cascades = [['messages', 'root_id', 'id', 'CASCADE'], ['users', 'user_id', 'id', 'CASCADE']];
        $columns = $connection->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'thread_replies' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
        if ($engine !== 'InnoDB' || $columns !== ['id', 'root_id', 'user_id', 'client_key', 'content', 'created_at']
            || array_map(static fn(array $index): array => [$index[0], $index[1], (int)$index[2]], $indexes) !== [
                ['idx_thread_reply_page', 'root_id', 1], ['idx_thread_reply_page', 'id', 1],
                ['uniq_thread_reply_request', 'root_id', 0], ['uniq_thread_reply_request', 'user_id', 0],
                ['uniq_thread_reply_request', 'client_key', 0],
            ] || $references('thread_replies') !== $cascades) {
            throw new RuntimeException('The thread replies table is incomplete.');
        }
        $followerKey = $connection->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'thread_followers' AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX")
            ->fetchAll(PDO::FETCH_COLUMN);
        if ($followerKey !== ['root_id', 'user_id'] || $references('thread_followers') !== $cascades) {
            throw new RuntimeException('The thread followers table is incomplete.');
        }
    }

    private static function installOpenMojiCodes(PDO $connection): void
    {
        $drop = stripos((string)$connection->query('SELECT VERSION()')->fetchColumn(), 'MariaDB') === false
            ? 'DROP CHECK' : 'DROP CONSTRAINT';
        $step = 0;
        foreach (self::TABLES as $table => $prefix) {
            $legacy = $prefix . '_v3';
            $current = $prefix . '_v4';
            $constraints = static fn() => Database::query(
                "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK'
                   AND CONSTRAINT_NAME IN (?, ?)",
                [$table, $legacy, $current]
            )->fetchAll(PDO::FETCH_COLUMN);
            if ($constraints() === [$legacy]) {
                $connection->exec("ALTER TABLE `$table` $drop `$legacy`,
                    MODIFY reaction_code VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                    ADD CONSTRAINT `$current` CHECK (CHAR_LENGTH(reaction_code) BETWEEN 2 AND 128)");
            }
            $column = Database::query(
                "SELECT CHARACTER_MAXIMUM_LENGTH, COLLATION_NAME, IS_NULLABLE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'reaction_code'",
                [$table]
            )->fetch(PDO::FETCH_ASSOC);
            $clause = Database::query(
                'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?', [$current]
            )->fetchColumn();
            $normalized = preg_replace('/[\x60()\s]/', '', strtolower((string)$clause));
            if ($constraints() !== [$current] || (int)($column['CHARACTER_MAXIMUM_LENGTH'] ?? 0) !== 128
                || ($column['COLLATION_NAME'] ?? '') !== 'ascii_bin' || ($column['IS_NULLABLE'] ?? '') !== 'NO'
                || $normalized !== 'char_lengthreaction_codebetween2and128') {
                throw new RuntimeException('The OpenMoji reaction schema is incomplete.');
            }
            if ($drop === 'DROP CHECK' && Database::query(
                'SELECT ENFORCED FROM information_schema.TABLE_CONSTRAINTS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
                [$table, $current]
            )->fetchColumn() !== 'YES') {
                throw new RuntimeException('The OpenMoji reaction constraint is not enforced.');
            }
            Setting::set(self::PROGRESS_KEY, (string)++$step);
        }
    }

    private static function installApiLimits(PDO $connection): void
    {
        $table = $connection->query("SELECT ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_rate_limits'")->fetchColumn();
        if ($table === false) {
            [$tables] = InstallDatabase::schema();
            $connection->exec($tables['api_rate_limits']);
        } elseif ($table !== 'InnoDB') {
            throw new RuntimeException('The API rate-limit table must use InnoDB.');
        }

        $columns = $connection->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'api_rate_limits'
                AND INDEX_NAME = 'uniq_api_rate_limit' AND NON_UNIQUE = 0
            ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
        if ($columns !== ['bucket_start', 'ip_address', 'user_id', 'route_key', 'method']) {
            throw new RuntimeException('The API rate-limit table needs the expected unique index.');
        }
    }

    private static function installGroupNotificationTypes(PDO $connection): void
    {
        $columnType = "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications' AND COLUMN_NAME = 'type' AND IS_NULLABLE = 'NO'";
        $original = 'enum(' . self::ORIGINAL_NOTIFICATION_TYPES . ')';
        $expected = 'enum(' . self::ORIGINAL_NOTIFICATION_TYPES . ',' . self::GROUP_NOTIFICATION_TYPES . ')';
        $current = $connection->query($columnType)->fetchColumn();
        if ($current === $original) {
            // Append enum values to preserve existing classifications and allow a retry after committed DDL.
            $connection->exec('ALTER TABLE notifications MODIFY COLUMN type ' . $expected . ' NOT NULL');
            $current = $connection->query($columnType)->fetchColumn();
        }
        if ($current !== $expected) {
            throw new RuntimeException('Unexpected notification type column.');
        }
    }

    private static function applyTable(PDO $connection, string $table, string $baseCheck, string $drop, bool $upgradingOpenMoji): void
    {
        $previousCheck = $baseCheck . '_v2';
        $newCheck = $baseCheck . '_v3';
        $openMojiCheck = $baseCheck . '_v4';
        $checks = Database::query(
            "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK'
                 AND CONSTRAINT_NAME IN (?, ?, ?, ?)",
            [$table, $baseCheck, $previousCheck, $newCheck, $openMojiCheck],
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($upgradingOpenMoji && $checks === [$openMojiCheck]) {
            // The final step verifies this table again before advancing the schema marker.
            return;
        }

        // A DDL statement can have committed before its journal write. Verify that state on retry.
        if ($checks === [$baseCheck] || $checks === [$previousCheck]) {
            $oldCheck = $checks[0];
            $codes = implode(',', array_map($connection->quote(...), ReactionCatalog::CODES));
            $connection->exec("ALTER TABLE `$table` $drop `$oldCheck`,
                ADD CONSTRAINT `$newCheck` CHECK (reaction_code IN ($codes))");
        } elseif ($checks !== [$newCheck]) {
            throw new RuntimeException('Unexpected reaction table constraints.');
        }

        $clause = Database::query(
            'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?',
            [$newCheck],
        )->fetchColumn();
        // MySQL may escape the generated string delimiters in information_schema.
        $normalized = is_string($clause)
            ? preg_replace("/_[a-z0-9]+(?=')|[\s()`]/i", '', str_replace("\\'", "'", $clause))
            : '';
        $expected = "reaction_codein'" . implode("','", ReactionCatalog::CODES) . "'";
        if (strcasecmp($normalized, $expected) !== 0) {
            throw new RuntimeException('The updated reaction constraint does not match the catalog.');
        }
        if ($drop === 'DROP CHECK' && Database::query(
            'SELECT ENFORCED FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ?',
            [$table, $newCheck],
        )->fetchColumn() !== 'YES') {
            throw new RuntimeException('The updated reaction constraint is not enforced.');
        }
    }
}
