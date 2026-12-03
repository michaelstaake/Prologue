<?php

declare(strict_types=1);

use Causette\Chat\ReactionCatalog;
use Causette\Installation\InstallDatabase;
use Causette\Installation\ReactionSchemaUpgrade;
use Causette\Messaging\ComposerDrafts;
use Causette\Messaging\SavedMessages;
use Causette\Messaging\ThreadReplies;

if (getenv('CAUSETTE_RECOVERY_FIXTURE') !== '1' || !is_readable('/run/mysqld/mysqld.sock')) {
    throw new LogicException('Run with the dedicated database socket in an isolated container.');
}

const DB_HOST = 'localhost';
const DB_NAME = 'causette_recovery_fixture';
const DB_USER = 'causette_fixture';
const DB_PASS = 'fixture-only-database-password';

ob_start();
$app = __DIR__ . '/../public_html/app/';
foreach (['core/Database.php', 'core/Model.php', 'core/RateLimiter.php', 'models/Setting.php', 'install/SetupConfiguration.php',
    'install/InstallDatabase.php', 'install/ReactionSchemaUpgrade.php'] as $file) {
    require_once $app . $file;
}

function requireReactionUpgrade(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = Database::getInstance();
$server = (string)$db->query('SELECT VERSION()')->fetchColumn();
$dropCheck = stripos($server, 'MariaDB') === false ? 'DROP CHECK' : 'DROP CONSTRAINT';
requireReactionUpgrade($db->query('SHOW TABLES')->fetchAll() === [], 'The upgrade fixture needs an empty database.');
$storage = sys_get_temp_dir() . '/reaction-upgrade-' . bin2hex(random_bytes(8));
requireReactionUpgrade(mkdir($storage, 0700), 'Could not create fixture storage.');
define('STORAGE_FILESYSTEM_ROOT', $storage);
(new InstallDatabase($storage))->install([
    'url' => 'https://reactions.example.test',
    'database' => ['host' => DB_HOST, 'name' => DB_NAME, 'user' => DB_USER, 'password' => DB_PASS],
], 'fixtureadmin', 'admin@example.test', 'fixture-only-reaction-password');
requireReactionUpgrade(
    $db->query("SHOW TABLES LIKE 'api_rate_limits'")->fetchColumn() === 'api_rate_limits',
    'Fresh installation must provision the API rate-limit table before any API request.',
);
requireReactionUpgrade(
    in_array('chat_drafts', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true),
    'Fresh installation must provision the composer draft table.',
);
$db->exec("INSERT INTO document_folders (id, owner_id, name) VALUES (19, 1, 'Existing folder')");
requireReactionUpgrade(
    $db->query("SHOW COLUMNS FROM document_folders LIKE 'color'")->fetchColumn() === 'color'
    && $db->query('SELECT color FROM document_folders WHERE id = 19')->fetchColumn() === 'default',
    'A fresh install must give newly created folders the default color.',
);
$db->exec("INSERT INTO users (id, username, email, password, user_number)
    VALUES (2, 'fixturepeer', 'peer@example.test', 'fixture-disabled-password', '1234123412341234')");
$db->exec("INSERT INTO chats (id, chat_number, type, created_by) VALUES (1, '1234123412341111', 'group', 1)");
$db->exec("INSERT INTO messages (id, chat_id, user_id, content) VALUES (1, 1, 1, 'Fixture message')");
$db->exec("INSERT INTO posts (id, user_id, content) VALUES (1, 1, 'Fixture post')");
$db->exec("INSERT INTO message_reactions (message_id, user_id, reaction_code) VALUES (1, 1, '1F44D')");
$db->exec("INSERT INTO post_reactions (post_id, user_id, reaction_code) VALUES (1, 1, '2665')");

foreach (['message' => '1F44D', 'post' => '2665'] as $kind => $oldCode) {
    $table = $kind . '_reactions';
    $base = 'chk_' . $kind . '_reactions_code';
    $db->exec("UPDATE `$table` SET reaction_code = '1F1EB-1F1F7' WHERE user_id = 1");
    requireReactionUpgrade(
        $db->query("SELECT reaction_code FROM `$table` WHERE user_id = 1")->fetchColumn() === '1F1EB-1F1F7',
        'Fresh installations must store multi-codepoint OpenMoji reactions.',
    );
    Database::query("UPDATE `$table` SET reaction_code = ? WHERE user_id = 1", [$oldCode]);
    $values = implode(',', array_map($db->quote(...), ReactionCatalog::CODES));
    $db->exec("ALTER TABLE `$table` $dropCheck `{$base}_v4`,
        MODIFY COLUMN reaction_code VARCHAR(12) NOT NULL,
        ADD CONSTRAINT `{$base}_v3` CHECK (reaction_code IN ($values))");
}

$legacy = array_slice(ReactionCatalog::CODES_V2, 0, 7);
foreach ([
    'previous catalog' => ['1.0.3', ['_v2', '_v2']],
    'upstream catalog' => ['1.0.1', ['', '']],
    'resumed update' => ['1.0.3', ['_v3', '_v2']],
] as $scenario => [$version, $generations]) {
    foreach (['message' => $generations[0], 'post' => $generations[1]] as $kind => $generation) {
        $table = $kind . '_reactions';
        $base = 'chk_' . $kind . '_reactions_code';
        $active = Database::query(
            "SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK'",
            [$table]
        )->fetchColumn();
        requireReactionUpgrade(in_array($active, [$base, $base . '_v2', $base . '_v3'], true), 'Unexpected fixture constraint.');
        $new = $base . $generation;
        $codes = match ($generation) {
            '' => $legacy,
            '_v2' => ReactionCatalog::CODES_V2,
            '_v3' => ReactionCatalog::CODES,
        };
        $values = implode(',', array_map($db->quote(...), $codes));
        $db->exec("ALTER TABLE `$table` $dropCheck `$active`, ADD CONSTRAINT `$new` CHECK (reaction_code IN ($values))");
    }

    Setting::set('database_version', $version);
    try {
        requireReactionUpgrade(ReactionSchemaUpgrade::apply($version), "$scenario must complete.");
    } catch (Throwable $failure) {
        $clause = $db->query("SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = 'chk_message_reactions_code_v3'")->fetchColumn();
        fwrite(STDERR, 'Updated message reaction constraint: ' . $clause . "\n");
        throw $failure;
    }
    requireReactionUpgrade(Setting::get('database_version') === '1.0.4', "$scenario must advance the catalog version.");
    requireReactionUpgrade($db->query('SELECT reaction_code FROM message_reactions WHERE user_id = 1')->fetchColumn() === '1F44D'
        && $db->query('SELECT reaction_code FROM post_reactions WHERE user_id = 1')->fetchColumn() === '2665',
        "$scenario must preserve both existing reactions.");
    echo "$scenario: passed\n";
}

$db->exec("INSERT INTO message_reactions (message_id, user_id, reaction_code) VALUES (1, 2, '1FAE0')");
$db->exec("INSERT INTO post_reactions (post_id, user_id, reaction_code) VALUES (1, 2, '1FAE0')");
echo "New codes persist in both reaction tables.\n";

$db->exec('DROP TABLE api_rate_limits');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.4', '1.0.5'), 'An older database must provision its rate-limit table.');
requireReactionUpgrade(Setting::get('database_version') === '1.0.5', 'The marker must reflect the API table upgrade.');
requireReactionUpgrade(!ReactionSchemaUpgrade::apply('1.0.4', '1.0.5'), 'A stale schema update must be refused.');

$db->beginTransaction();
RateLimiter::enforceApiLimit('/api/chats', 'GET');
requireReactionUpgrade($db->inTransaction(), 'An API request must not issue implicit-commit DDL.');
requireReactionUpgrade((int)$db->query('SELECT SUM(request_count) FROM api_rate_limits')->fetchColumn() === 1,
    'An ordinary request must still consume its budget.');
$db->rollBack();

RateLimiter::enforceApiLimit('/api/chats', 'GET');
Setting::set('database_version', '1.0.4');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.4', '1.0.5'), 'An update interrupted after table creation must resume.');
requireReactionUpgrade((int)$db->query('SELECT SUM(request_count) FROM api_rate_limits')->fetchColumn() === 1,
    'Resuming a migration must preserve existing counters.');
echo "Fresh provisioning, resumed upgrade and API DML passed.\n";

$db->exec("ALTER TABLE notifications MODIFY COLUMN type
    ENUM('message','call','friend_request','friend_request_accepted','report','poke') NOT NULL");
$db->exec("INSERT INTO notifications (user_id, type, title, message) VALUES (1, 'report', 'Existing', 'Fixture')");
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.5', '1.0.6'), 'The current schema must accept the notifications upgrade.');
$joinTypes = ['group_join_request', 'group_join_approved', 'group_join_denied'];
foreach ($joinTypes as $type) {
    Database::query("INSERT INTO notifications (user_id, type, title, message) VALUES (1, ?, 'Group', 'Fixture')", [$type]);
}
requireReactionUpgrade(
    $db->query('SELECT type FROM notifications ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === ['report', ...$joinTypes],
    'Existing and group join notifications must both survive the migration.',
);
requireReactionUpgrade(Setting::get('database_version') === '1.0.6', 'The marker must reflect the notification type upgrade.');

Setting::set('database_version', '1.0.5');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.5', '1.0.6'), 'An interrupted update with the altered column must resume.');
requireReactionUpgrade((int)$db->query('SELECT COUNT(*) FROM notifications')->fetchColumn() === 4,
    'Resuming migrations must preserve all notifications.');

$db->exec('DROP TABLE api_rate_limits');
Setting::set('database_version', '1.0.3');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.3', '1.0.6'), 'Direct upgrades must include previous migrations.');
requireReactionUpgrade(
    $db->query("SHOW TABLES LIKE 'api_rate_limits'")->fetchColumn() === 'api_rate_limits'
    && $db->query('SELECT type FROM notifications ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === ['report', ...$joinTypes],
    'Direct upgrades must provision the API rate-limit table and preserve notifications.',
);
echo "Group notification types, retained data, resumed update and direct upgrade passed.\n";

$db->exec("ALTER TABLE message_reactions $dropCheck chk_message_reactions_code_v3,
    MODIFY COLUMN reaction_code VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    ADD CONSTRAINT chk_message_reactions_code_v4 CHECK (CHAR_LENGTH(reaction_code) BETWEEN 2 AND 128)");
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.6', '1.0.7'), 'The interrupted OpenMoji upgrade must resume.');
requireReactionUpgrade(Setting::get('database_version') === '1.0.7', 'Both tables must be updated before the marker advances.');
foreach (['message' => '1F44D', 'post' => '2665'] as $kind => $oldCode) {
    $table = $kind . '_reactions';
    $db->exec("UPDATE `$table` SET reaction_code = '1F1EB-1F1F7' WHERE user_id = 2");
    requireReactionUpgrade(
        $db->query("SELECT reaction_code FROM `$table` ORDER BY user_id")->fetchAll(PDO::FETCH_COLUMN)
            === [$oldCode, '1F1EB-1F1F7'],
        'The upgrade must preserve existing reactions and support compound emoji.',
    );
}
echo "Expanded reaction catalog and interrupted upgrade passed.\n";

$db->exec('DROP TABLE thread_reply_reactions');
$db->exec('ALTER TABLE attachments DROP FOREIGN KEY fk_attachment_thread_reply, DROP COLUMN thread_reply_id');
$db->exec('DROP TABLE IF EXISTS thread_followers');
$db->exec('DROP TABLE IF EXISTS thread_replies');
$db->exec('CREATE TABLE thread_replies (id INT PRIMARY KEY) ENGINE=InnoDB');
$rejected = false;
try {
    ReactionSchemaUpgrade::apply('1.0.7', '1.0.8');
} catch (RuntimeException) {
    $rejected = true;
}
requireReactionUpgrade($rejected && Setting::get('database_version') === '1.0.7',
    'The thread migration must refuse a malformed pre-existing table and preserve the version marker.');
$db->exec('DROP TABLE thread_replies');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.7', '1.0.8'), 'The thread migration must create a usable table.');
requireReactionUpgrade(Setting::get('database_version') === '1.0.8', 'The thread migration must advance the marker.');
$db->exec("INSERT INTO thread_replies (root_id, user_id, client_key, content)
    VALUES (1, 2, '378a9c19-237a-4f09-98a4-719766ec004e', 'Fixture reply')");
$db->exec('INSERT INTO thread_followers (root_id, user_id) VALUES (1, 2)');
Setting::set('database_version', '1.0.7');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.7', '1.0.8'), 'The thread migration must resume after committed DDL.');
requireReactionUpgrade($db->query('SELECT content FROM thread_replies')->fetchColumn() === 'Fixture reply',
    'Resuming the migration must preserve replies.');
requireReactionUpgrade((int)$db->query('SELECT user_id FROM thread_followers')->fetchColumn() === 2,
    'Resuming the migration must preserve followers.');
foreach (['models/Chat.php', 'models/User.php', 'models/Message.php', 'core/ThreadReplies.php', 'core/SavedMessages.php'] as $file) {
    require_once $app . $file;
}
$db->exec('INSERT INTO chat_members (chat_id, user_id) VALUES (1, 1), (1, 2)');
$db->exec("UPDATE messages SET created_at = '2026-01-01 12:00:00' WHERE id = 1");
for ($i = 0; $i < 105; $i++) {
    $db->exec("INSERT INTO messages (chat_id, user_id, content, created_at) VALUES (1, 1, 'Later', '2026-01-02 12:00:00')");
}
requireReactionUpgrade(!in_array(1, array_map('intval', array_column(Message::timelineForView(1), 'id')), true),
    'The fixture should have more than one window of messages.');
requireReactionUpgrade(array_map('intval', array_column(Message::timelineForView(1, 1), 'id')) === [1]
    && Message::timelineForView(1, 999999) === [], 'An older permalink must load an authorized bounded snapshot.');
$db->exec("INSERT INTO chats (id, chat_number, type, created_by) VALUES (2, '1234123412342222', 'group', 1)");
requireReactionUpgrade(Message::timelineForView(2, 1) === [], 'A message permalink must stay within its conversation.');
requireReactionUpgrade(SavedMessages::update(1, 1, true) === 'updated' && SavedMessages::update(1, 1, true) === 'updated'
    && SavedMessages::ids(1) === [1] && SavedMessages::ids(2) === [], 'InnoDB must persist account-scoped bookmarks idempotently.');
ThreadReplies::follow(1, 1, true);
ThreadReplies::follow(1, 1, true);
requireReactionUpgrade(ThreadReplies::followers(1, 2) === [1], 'An idempotent follow should reach only the remaining eligible follower.');
$db->beginTransaction();
try {
    requireReactionUpgrade(ThreadReplies::root(1, 2, true) !== null, 'A member must be able to lock the message before replying.');
    $reused = ThreadReplies::reply(1, 2, '378a9c19-237a-4f09-98a4-719766ec004e', 'Fixture reply');
    requireReactionUpgrade($reused !== null && !$reused['created'], 'The same send must acknowledge the existing row.');
} finally {
    $db->rollBack();
}
$db->exec('DELETE FROM messages WHERE id = 1');
requireReactionUpgrade((int)$db->query('SELECT COUNT(*) FROM thread_replies')->fetchColumn() === 0
    && (int)$db->query('SELECT COUNT(*) FROM thread_followers')->fetchColumn() === 0,
    'Permanently deleting a root message must also delete its replies and followers.');
echo "Thread migration, interrupted update and reply cascade passed.\n";

$db->exec('DROP TABLE chat_drafts');
$db->exec('CREATE TABLE chat_drafts (member_id INT PRIMARY KEY) ENGINE=InnoDB');
$rejected = false;
try {
    ReactionSchemaUpgrade::apply('1.0.8', '1.0.9');
} catch (RuntimeException) {
    $rejected = true;
}
requireReactionUpgrade($rejected && Setting::get('database_version') === '1.0.8',
    'The draft migration must refuse a malformed table and preserve the version marker.');
$db->exec('DROP TABLE chat_drafts');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.8', '1.0.9')
    && Setting::get('database_version') === '1.0.9', 'An existing installation must upgrade to the draft schema.');

Setting::set('database_version', '1.0.8');
$db->exec('ALTER TABLE chat_drafts MODIFY revision INT NOT NULL');
$rejected = false;
try {
    ReactionSchemaUpgrade::apply('1.0.8', '1.0.9');
} catch (RuntimeException) {
    $rejected = true;
}
requireReactionUpgrade($rejected && Setting::get('database_version') === '1.0.8',
    'The draft migration must refuse a signed revision column and preserve the old marker.');
$db->exec('ALTER TABLE chat_drafts MODIFY revision INT UNSIGNED NOT NULL');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.8', '1.0.9'), 'An unsigned revision column must pass migration.');

require_once $app . 'core/ComposerDrafts.php';
$draftText = str_repeat('🙂', ComposerDrafts::MAX_LENGTH);
$saved = ComposerDrafts::save(1, 1, $draftText, 0);
requireReactionUpgrade($saved === ['draft' => ['text' => $draftText, 'revision' => 1], 'accepted' => true]
    && ComposerDrafts::get(1, 2) === ['text' => '', 'revision' => 0],
    'InnoDB must persist the full Unicode limit and isolate drafts for members of the same conversation.');

Setting::set('database_version', '1.0.8');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.8', '1.0.9')
    && ComposerDrafts::get(1, 1) === $saved['draft'], 'A resumed migration must preserve saved drafts.');
$cleared = ComposerDrafts::save(1, 1, '', 1);
requireReactionUpgrade($cleared === ['draft' => ['text' => '', 'revision' => 2], 'accepted' => true]
    && ComposerDrafts::save(1, 1, $draftText, 1) === ['draft' => $cleared['draft'], 'accepted' => false],
    'A stale writer must see the cleared revision in InnoDB.');

$db->exec('DELETE FROM chat_members WHERE chat_id = 1 AND user_id = 1');
requireReactionUpgrade(ComposerDrafts::get(1, 1) === null
    && (int)$db->query('SELECT COUNT(*) FROM chat_drafts')->fetchColumn() === 0,
    'Membership revocation must delete the draft row.');

$db->exec('DROP TABLE thread_followers');
$db->exec('DROP TABLE thread_replies');
Setting::set('database_version', '1.0.7');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.7', '1.0.9')
    && Setting::get('database_version') === '1.0.9'
    && (int)$db->query('SELECT COUNT(*) FROM thread_replies')->fetchColumn() === 0,
    'Direct upgrades must provision the skipped thread schema as well as drafts.');
echo "Composer drafts migrate, resume, preserve revisions, and cascade with membership removal.\n";

Setting::set('database_version', '1.0.11');
$db->exec('ALTER TABLE chat_members DROP COLUMN manually_unread');
$db->exec('ALTER TABLE thread_replies DROP COLUMN edited_at, DROP COLUMN deleted_at, DROP COLUMN original_content_digest');
$db->exec('ALTER TABLE documents MODIFY display_name VARCHAR(10) NULL DEFAULT NULL');
try {
    ReactionSchemaUpgrade::apply('1.0.11', '1.0.12');
    throw new LogicException('An incompatible Documents column must prevent an update.');
} catch (RuntimeException $error) {
    requireReactionUpgrade(str_contains($error->getMessage(), 'conversation actions migration'),
        'The incompatible column must fail schema verification.');
}
requireReactionUpgrade(Setting::get('database_version') === '1.0.11'
    && $db->query("SHOW COLUMNS FROM attachments LIKE 'thread_reply_id'")->fetchColumn() === 'thread_reply_id',
    'After committed intermediate DDL, the installed marker must remain at 1.0.11.');
$db->exec('ALTER TABLE documents DROP COLUMN display_name');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.11', '1.0.12')
    && Setting::get('database_version') === '1.0.12',
    'The migration must resume and verify the full schema after the operator repairs the conflict.');
echo "Conversation actions migration rejects an incompatible column and resumes after committed DDL.\n";

$db->exec("INSERT INTO documents (id, owner_id, folder_id, original_name, file_extension, file_size)
    VALUES ('11111111111111111111111111111111', 1, 19, 'Retained file.pdf', 'pdf', 11)");
$db->exec("ALTER TABLE document_folders MODIFY color VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'blue'");
try {
    ReactionSchemaUpgrade::apply('1.0.12', '1.0.13');
    throw new LogicException('An incompatible folder color default must prevent an update.');
} catch (RuntimeException $error) {
    requireReactionUpgrade(str_contains($error->getMessage(), 'folder colors migration'),
        'The incompatible color default must fail schema verification.');
}
requireReactionUpgrade(Setting::get('database_version') === '1.0.12',
    'A refused folder color update must leave the previous version marker intact.');
$db->exec('ALTER TABLE document_folders DROP COLUMN color');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.12', '1.0.13')
    && Setting::get('database_version') === '1.0.13', 'Upgrade from the previous schema must add the folder color.');
requireReactionUpgrade($db->query('SELECT color FROM document_folders WHERE id = 19')->fetchColumn() === 'default'
    && (int)$db->query("SELECT folder_id FROM documents WHERE id = '11111111111111111111111111111111'")->fetchColumn() === 19,
    'The upgrade must preserve existing folders and file references and give them the default color.');
$db->exec("UPDATE document_folders SET color = 'blue' WHERE id = 19");
Setting::set('database_version', '1.0.12');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.12', '1.0.13')
    && $db->query('SELECT color FROM document_folders WHERE id = 19')->fetchColumn() === 'blue',
    'Retrying after the color column has already been created must preserve its contents.');
$db->exec('ALTER TABLE document_folders DROP COLUMN color');
Setting::set('database_version', '1.0.10');
requireReactionUpgrade(ReactionSchemaUpgrade::apply('1.0.10', '1.0.13')
    && Setting::get('database_version') === '1.0.13'
    && $db->query('SELECT color FROM document_folders WHERE id = 19')->fetchColumn() === 'default',
    'Direct upgrades from before the folder release must provision the color without losing folders.');
echo "Folder colors install, upgrade, resume, and preserve existing folders and document references.\n";

foreach (['core/Controller.php', 'models/ApiKey.php', 'models/Attachment.php', 'controllers/AdminUserController.php'] as $file) {
    require_once $app . $file;
}

final class Auth
{
    public static int $accountId = 1;
    public static function requireAuth(): object { return self::user(); }
    public static function user(): object { return (object)['id' => self::$accountId, 'role' => self::$accountId === 1 ? 'admin' : 'user']; }
    public static function csrfValidate(): void
    {
        requireReactionUpgrade(($_POST['csrf_token'] ?? '') === 'fixture-csrf', 'Expected administrator CSRF token.');
    }
}

$adminAction = new class extends AdminUserController {
    public array $response = [];
    protected function json($data, $status = 200) { $this->response = [$status, $data]; }
};
$db->exec("INSERT INTO users (id, username, email, password, user_number) VALUES
    (3, 'fixturepurge', 'purge@example.test', 'disabled', '1234123412341235'),
    (4, 'fixtureother', 'deleted-retained-2@prologue.local.invalid', 'disabled', '1234123412341236')");
$root = (int)$db->query('SELECT MIN(id) FROM messages WHERE chat_id = 1')->fetchColumn();
$db->exec("INSERT INTO messages (chat_id, user_id, content) VALUES (1, 2, 'Peer root')");
$peerRoot = (int)$db->lastInsertId();
$reply = $db->prepare('INSERT INTO thread_replies (root_id, user_id, client_key, content) VALUES (?, ?, ?, ?)');
$reply->execute([$root, 2, 'e82e2881-0800-4bc5-a6a1-338ef4dcf770', 'Reply on another root']);
$retainedReply = (int)$db->lastInsertId();
$reply->execute([$peerRoot, 2, 'e82e2881-0800-4bc5-a6a1-338ef4dcf770', 'Reply on own root']);
$reply->execute([$root, 3, 'e82e2881-0800-4bc5-a6a1-338ef4dcf770', 'Reply to purge']);
$purgedReply = (int)$db->lastInsertId();
$fixtureAttachment = $db->prepare("INSERT INTO attachments
    (chat_id, user_id, message_id, thread_reply_id, original_name, file_name, file_extension, mime_type, file_size, status)
    VALUES (1, ?, ?, ?, 'fixture.pdf', ?, 'pdf', 'application/pdf', 7, 'submitted')");
$createThreadFile = static function (int $owner, string $ownerNumber, int $replyId, string $fileName)
    use ($storage, $fixtureAttachment, $root): string {
    $directory = $storage . '/attachments/' . $ownerNumber;
    requireReactionUpgrade(mkdir($directory, 0700, true), 'Unable to create the fixture attachment directory.');
    $path = $directory . '/' . $fileName . '.pdf';
    requireReactionUpgrade(file_put_contents($path, 'fixture') === 7, 'Unable to create the fixture attachment bytes.');
    $fixtureAttachment->execute([$owner, $root, $replyId, $fileName]);
    return $path;
};
$retainedPath = $createThreadFile(2, '1234123412341234', $retainedReply, '1111222233334444');
$purgedPath = $createThreadFile(3, '1234123412341235', $purgedReply, '9999888877776666');
$purgedAttachment = (int)$db->lastInsertId();
Database::query("INSERT INTO attachments
    (chat_id, user_id, message_id, original_name, file_name, file_extension, mime_type, file_size, status, dedup_source_id)
    VALUES (1, 1, ?, 'copy.pdf', '1234567890123456', 'pdf', 'application/pdf', 7, 'submitted', ?)",
    [$root, $purgedAttachment]);
$survivingCopy = (int)$db->lastInsertId();

$_POST = ['user_id' => 2, 'retain_messages' => 1, 'csrf_token' => 'fixture-csrf'];
$adminAction->delete();
requireReactionUpgrade($adminAction->response === [200, ['success' => true, 'retain_messages' => true]],
    'An administrator must be able to retain authored messages.');
$retainedRoot = Database::query('SELECT user_id FROM messages WHERE id = ?', [$peerRoot])->fetchColumn();
$retainedIdentity = Database::query('SELECT username, is_banned FROM users WHERE id = ?', [$retainedRoot])->fetch();
requireReactionUpgrade((int)$retainedRoot > 4 && $retainedIdentity->username === 'fixturepeer' && (int)$retainedIdentity->is_banned === 1,
    'Retention must create a separate disabled identity, even when another account already has a legacy placeholder address.');
$retainedReplies = Database::query('SELECT content FROM thread_replies WHERE user_id = ? ORDER BY id', [$retainedRoot])->fetchAll(PDO::FETCH_COLUMN);
requireReactionUpgrade($retainedReplies === ['Reply on another root', 'Reply on own root'],
    'Retention must preserve authored replies under the same identity as the retained root.');
$retainedFile = Database::query('SELECT a.user_id, u.user_number FROM attachments a JOIN users u ON u.id = a.user_id
    WHERE a.thread_reply_id = ?', [$retainedReply])->fetch();
requireReactionUpgrade($retainedFile && (int)$retainedFile->user_id === (int)$retainedRoot
    && $retainedFile->user_number === '1234123412341234' && file_get_contents($retainedPath) === 'fixture',
    'Retention must preserve the reply attachment and its original private bytes.');
$_POST = ['user_id' => 3, 'retain_messages' => 0, 'csrf_token' => 'fixture-csrf'];
$adminAction->delete();
requireReactionUpgrade($adminAction->response === [200, ['success' => true, 'retain_messages' => false]]
    && (int)$db->query('SELECT COUNT(*) FROM thread_replies WHERE user_id = 3')->fetchColumn() === 0,
    'Full account deletion must still purge that account’s replies.');
requireReactionUpgrade(!is_file($purgedPath), 'Purging an account must remove its reply attachment bytes.');
$copyOwner = Database::query('SELECT a.dedup_source_id, u.user_number FROM attachments a JOIN users u ON u.id = a.user_id
    WHERE a.id = ?', [$survivingCopy])->fetch();
requireReactionUpgrade($copyOwner && $copyOwner->dedup_source_id === null
    && file_get_contents($storage . '/attachments/' . $copyOwner->user_number . '/1234567890123456.pdf') === 'fixture',
    'Purging the owner of shared bytes must leave a surviving deduplicated attachment intact.');
echo "Account deletion preserves or purges thread replies as requested.\n";

require_once $app . 'core/Router.php';
final class FixtureApiController
{
    public static array $resolvedIds = [];
    public function show(array $params): void { self::$resolvedIds[] = $params['thread_id']; }
}
final class ErrorHandler
{
    public static function abort(int $status, string $message, array $context = []): never
    {
        throw new RuntimeException($message, $status);
    }
}
$router = new Router();
$router->get('/api/fixture-threads/{thread_id}', 'FixtureApiController@show');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '192.0.2.1';
$_SESSION['user_id'] = 1;
$router->dispatch('/api/fixture-threads/15');
$router->dispatch('/api/fixture-threads/16');
requireReactionUpgrade(FixtureApiController::$resolvedIds === ['15', '16'], 'Registered API requests must still dispatch.');
$counters = static fn(): array => $db->query("SELECT route_key, SUM(request_count) FROM api_rate_limits
    WHERE ip_address = '192.0.2.1' AND user_id = 1 GROUP BY route_key")->fetchAll(PDO::FETCH_KEY_PAIR);
$before = $counters();
requireReactionUpgrade(array_map('intval', $before) === ['/api/fixture-threads/:id' => 2],
    'Registered resources must share a fixed route bucket.');
try {
    $router->dispatch('/api/fixture-unregistered');
    throw new LogicException('An unregistered route must not dispatch.');
} catch (RuntimeException $error) {
    requireReactionUpgrade($error->getCode() === 404 && $counters() === $before,
        'An unregistered route must return 404 without creating a rate bucket.');
}
echo "API limits count registered route families and ignore unregistered routes.\n";

require_once $app . 'controllers/ChatController.php';
define('APP_VERSION', (require $app . '../version.php')['app_version']);
$preview = new class extends ChatController {
    public array $response = [];
    protected function json($data, $status = 200) { $this->response = [$status, $data]; }
};
$_SERVER['HTTP_X_CAUSETTE_VIEW'] = 'group-access';
$db->exec("UPDATE chats SET title = 'Fixture group', non_member_visibility = 'public' WHERE id = 2");
$db->exec('INSERT INTO chat_members (chat_id, user_id) VALUES (2, 1), (2, 4)');
$db->exec("INSERT INTO messages (chat_id, user_id, content) VALUES (2, 1, 'Before moderation'), (2, 1, 'Removed message')");
$target = ['chat_number' => '1234-1234-1234-2222'];
$preview->show($target);
requireReactionUpgrade(array_column($preview->response[1]['rows'], 'text') === ['Before moderation', 'Removed message'],
    'An active member must see the current group preview.');
$db->exec("UPDATE messages SET content = 'After moderation' WHERE chat_id = 2 AND content = 'Before moderation'");
$db->exec("DELETE FROM messages WHERE chat_id = 2 AND content = 'Removed message'");
$preview->show($target);
requireReactionUpgrade(array_column($preview->response[1]['rows'], 'text') === ['After moderation']
    && array_keys($preview->response[1]['rows'][0]) === ['text', 'author', 'timestamp'],
    'The fresh preview must omit removed and superseded text and expose only its public fields.');
$preview->response = [];
Auth::$accountId = 4;
$db->exec('DELETE FROM chat_members WHERE chat_id = 2 AND user_id = 4');
$preview->show($target);
requireReactionUpgrade(http_response_code() === 404 && $preview->response === [], 'A removed member must not receive a preview.');
Auth::$accountId = 1;
$db->exec('UPDATE chats SET deleted_at = CURRENT_TIMESTAMP WHERE id = 2');
$preview->show($target);
requireReactionUpgrade(http_response_code() === 404 && $preview->response === [], 'An archived group must not return a preview.');
echo "Group previews reflect edits and deletion and respect current membership and archive state.\n";
