<?php

declare(strict_types=1);

ob_start();

require_once __DIR__ . '/../public_html/app/core/Controller.php';
require_once __DIR__ . '/../public_html/app/core/Model.php';
require_once __DIR__ . '/../public_html/app/models/Chat.php';
require_once __DIR__ . '/../public_html/app/models/Message.php';
require_once __DIR__ . '/../public_html/app/models/User.php';
require_once __DIR__ . '/../public_html/app/controllers/ChatController.php';
require_once __DIR__ . '/../public_html/app/controllers/NotificationController.php';

const DB_NAME = 'message-mutation-fixture';

final class MutationResponse extends RuntimeException
{
    public function __construct(public int $status, public array $payload = []) {}
}

final class MutationController extends ChatController
{
    protected function json($data, $status = 200): never
    {
        throw new MutationResponse($status, $data);
    }
}

final class MutationNotificationController extends NotificationController
{
    protected function json($data, $status = 200): never
    {
        throw new MutationResponse($status, $data);
    }
}

final class Auth
{
    public static int $viewer = 1;
    public static string $role = 'user';
    public static bool $csrfValid = true;

    public static function requireAuth(): void
    {
        if (self::$viewer === 0) {
            throw new MutationResponse(401);
        }
    }

    public static function csrfValidate(): void
    {
        if (!self::$csrfValid) {
            throw new MutationResponse(403);
        }
    }

    public static function user(): object
    {
        return (object) ['id' => self::$viewer, 'role' => self::$role, 'username' => 'alice'];
    }
}

final class Setting
{
    public static array $overrides = [];
    public static function get(string $key): ?string
    {
        return self::$overrides[$key] ?? match ($key) {
            'group_edit_window_1', 'group_delete_window_1' => '600',
            default => null,
        };
    }

    public static function set(string $key, string $value): void
    {
        self::$overrides[$key] = $value;
    }

    public static function getMany(array $keys): array
    {
        return array_intersect_key(self::$overrides, array_fill_keys($keys, true));
    }
}

final class Database
{
    public static PDO $connection;
    public static bool $attachmentLockHeld = false;

    public static function getInstance(): PDO
    {
        return self::$connection;
    }

    public static function query(string $sql, array $parameters = []): PDOStatement
    {
        if (str_contains($sql, 'GET_LOCK') || str_contains($sql, 'RELEASE_LOCK')) {
            self::$attachmentLockHeld = str_contains($sql, 'GET_LOCK');
            $sql = 'SELECT 1 WHERE ? IS NOT NULL';
        } elseif (str_contains($sql, 'INFORMATION_SCHEMA.COLUMNS')) {
            $sql = "SELECT COUNT(*) FROM pragma_table_info('chats') WHERE name = 'deleted_at'";
        }
        $statement = self::$connection->prepare(str_replace(
            ['NOW()', ' FOR UPDATE', 'ON DUPLICATE KEY UPDATE user_id = user_id'],
            ['CURRENT_TIMESTAMP', '', 'ON CONFLICT DO NOTHING'], $sql,
        ));
        $statement->execute($parameters);
        return $statement;
    }
}

final class Notification
{
    public static array $previews = [];
    public static array $links = [];

    public static function createInAppBatch(array $notifications): void
    {
        foreach ($notifications as $notification) self::create(...$notification);
    }

    public static function create(int $userId, string $type, string $title, string $message, string $link): void
    {
        self::$previews[$userId] = $message;
        self::$links[$userId] = $link;
    }
}

final class WebPushService
{
    public static array $recipientBatches = [];
    public static array $storeLocksDuringPush = [];

    public static function sendForThreadRecipients(array $userIds): void
    {
        self::$recipientBatches[] = $userIds;
        self::$storeLocksDuringPush[] = Database::$attachmentLockHeld || Database::$connection->inTransaction();
    }

    public static function reportUnexpectedFailure(): void {}
}

final class Attachment
{
    public static int $deletions = 0;
    public static array $expiredReplyAttachments = [];

    public static function markPendingSubmitted(int $chatId, int $owner, int $messageId, array $ids, ?int $replyId = null): bool
    {
        foreach ($ids as $id) {
            $updated = Database::query(
                "UPDATE attachments SET message_id = ?, status = 'submitted'
                 WHERE chat_id = ? AND user_id = ? AND id = ? AND status = 'pending'",
                [$messageId, $chatId, $owner, $id]
            );
            if ($updated->rowCount() !== 1) return false;
            if ($replyId !== null) {
                Database::query('UPDATE attachments SET thread_reply_id = ? WHERE id = ?', [$replyId, $id]);
            }
        }
        return true;
    }

    public static function deleteSubmittedForMessage(int $messageId): bool
    {
        self::$deletions++;
        return Database::query('DELETE FROM messages WHERE id = ?', [$messageId])->rowCount() === 1;
    }

    public static function expireThreadReplyAttachments(int $replyId): void
    {
        self::$expiredReplyAttachments[] = $replyId;
    }

    public static function cleanupDeletedThreadReply(int $replyId): void {}

    public static function attachSubmittedToThreadReplies(array &$replies): void
    {
        foreach ($replies as $reply) {
            $reply->attachments = [];
        }
    }

    public static function listPendingForChatUser(int $chatId, int $userId, ?int $rootId = null): array
    {
        return [];
    }

    public static function deleteSubmittedById(int $attachmentId, string $reason): bool
    {
        self::$deletions++;
        return Database::query('DELETE FROM attachments WHERE id = ?', [$attachmentId])->rowCount() === 1;
    }

    public static function deletePendingByIdForUser(int $attachmentId, int $userId): ?bool
    {
        self::$deletions++;
        return Database::query("DELETE FROM attachments WHERE id = ? AND user_id = ? AND status = 'pending'",
            [$attachmentId, $userId])->rowCount() === 1;
    }
}

$legacy = in_array('--legacy', $argv, true);
date_default_timezone_set('UTC');
Database::$connection = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
]);
Database::$connection->exec('CREATE TABLE chats (id INTEGER PRIMARY KEY, type TEXT'
    . ($legacy ? ')' : ', deleted_at TEXT)'));
Database::$connection->exec('CREATE TABLE chat_members (chat_id INTEGER, user_id INTEGER)');
Database::$connection->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, user_number TEXT)');
Database::$connection->exec("INSERT INTO users VALUES (1, 'alice', '1000000000000001'), (2, 'bruno', '1000000000000002')");
Database::$connection->exec('CREATE TABLE messages (id INTEGER PRIMARY KEY, chat_id INTEGER, user_id INTEGER,'
    . ' content TEXT, created_at TEXT, edited_at TEXT, quoted_message_id INTEGER)');
Database::$connection->exec('CREATE TABLE attachments (id INTEGER PRIMARY KEY, chat_id INTEGER, user_id INTEGER,'
    . ' message_id INTEGER, status TEXT, submitted_at TEXT)');
Database::$connection->exec("INSERT INTO chats (id, type) VALUES (1, 'group'), (2, 'personal')");
Database::$connection->exec('INSERT INTO chat_members VALUES (1, 1), (1, 2), (1, 3), (2, 1)');

$cases = [
    'current author in active group' => [],
    'older direct message' => ['chat' => 2, 'old' => true],
    'administrator in active group' => ['viewer' => 3, 'role' => 'admin', 'old' => true],
    'quoted message' => ['quoted' => true, 'status' => 403],
    'expired deadline' => ['old' => true, 'status' => 403],
    'different author' => ['viewer' => 2, 'status' => 403],
    'administrator without membership' => ['viewer' => 4, 'role' => 'admin', 'status' => 404],
    'anonymous' => ['viewer' => 0, 'status' => 401],
    'invalid form token' => ['csrf' => false, 'status' => 403],
    'non-scalar identifier' => ['messageId' => ['1'], 'status' => 400],
];
if (!$legacy) {
    $cases['author in archived group'] = ['archived' => true, 'status' => 404];
    $cases['administrator in archived group'] = ['archived' => true, 'viewer' => 3, 'role' => 'admin', 'status' => 404];
}

\Causette\Localization\Locale::initializeForAccount('fr', 'en');
$failures = 0;
foreach (['editMessage', 'deleteMessage'] as $action) {
    $actionCases = $cases;
    if ($action === 'editMessage') {
        $actionCases['non-scalar content'] = ['content' => ['draft'], 'status' => 400];
        $actionCases['invalid text encoding'] = ['content' => "\xFF", 'status' => 400];
    }
    foreach ($actionCases as $name => $case) {
        $chat = $case['chat'] ?? 1;
        $expected = $case['status'] ?? 200;
        Database::query('DELETE FROM messages');
        if (!$legacy) {
            Database::query('UPDATE chats SET deleted_at = ? WHERE id = 1',
                [!empty($case['archived']) ? '2026-01-01 00:00:00' : null]);
        }
        Database::query('INSERT INTO messages (id, chat_id, user_id, content, created_at) VALUES (1, ?, 1, ?, ?)',
            [$chat, 'Original text', gmdate('Y-m-d H:i:s', time() - (!empty($case['old']) ? 3600 : 1))]);
        if (!empty($case['quoted'])) {
            Database::query("INSERT INTO messages VALUES (2, ?, 2, 'Reply', CURRENT_TIMESTAMP, NULL, 1)", [$chat]);
        }
        Auth::$viewer = $case['viewer'] ?? 1;
        Auth::$role = $case['role'] ?? 'user';
        Auth::$csrfValid = $case['csrf'] ?? true;
        Attachment::$deletions = 0;
        $_POST = ['message_id' => $case['messageId'] ?? '1', 'content' => $case['content'] ?? '  Revised text  '];
        try {
            (new MutationController())->$action();
            $response = 'no response';
        } catch (MutationResponse $result) {
            $response = $result->status;
        } catch (Throwable $failure) {
            $response = $failure::class . ': ' . $failure->getMessage();
        }
        $stored = Database::query('SELECT content, edited_at FROM messages WHERE id = 1')->fetch();
        $shouldDelete = $expected === 200 && $action === 'deleteMessage';
        $shouldEdit = $expected === 200 && $action === 'editMessage';
        if ($response !== $expected || Attachment::$deletions !== (int) $shouldDelete
            || ($shouldDelete ? $stored !== false : (!$stored
                || $stored->content !== ($shouldEdit ? 'Revised text' : 'Original text')
                || ($stored->edited_at !== null) !== $shouldEdit))
        ) {
            fwrite(STDERR, "$action — $name: expected HTTP $expected with matching stored state, got $response.\n");
            $failures++;
        }
    }
}
Auth::$csrfValid = true;
$attachmentCases = [
    'submitted attachment in active group' => [false, 1, 'user', '1', 200],
    'non-scalar attachment identifier' => [false, 1, 'user', ['1'], 400],
];
if (!$legacy) {
    $attachmentCases['author in archived group'] = [true, 1, 'user', '1', 404];
    $attachmentCases['administrator in archived group'] = [true, 3, 'admin', '1', 404];
    $attachmentCases['author may discard unfinished upload in archived group'] = [true, 1, 'user', '1', 200, 'pending'];
}
foreach ($attachmentCases as $name => $case) {
    [$archived, $viewer, $role, $attachmentId, $expected] = $case;
    $attachmentStatus = $case[5] ?? 'submitted';
    if (!$legacy) {
        Database::query('UPDATE chats SET deleted_at = ? WHERE id = 1', [$archived ? '2026-01-01 00:00:00' : null]);
    }
    Database::query('DELETE FROM attachments');
    Database::query('INSERT INTO attachments VALUES (1, 1, 1, NULL, ?, CURRENT_TIMESTAMP)', [$attachmentStatus]);
    Auth::$viewer = $viewer;
    Auth::$role = $role;
    Attachment::$deletions = 0;
    $_POST = ['attachment_id' => $attachmentId, 'pending_only' => $attachmentStatus === 'pending' ? '1' : '0'];
    try {
        (new MutationController())->deleteAttachment();
        $response = 'no response';
    } catch (MutationResponse $result) {
        $response = $result->status;
    }
    $shouldDelete = $expected === 200;
    if ($response !== $expected || Attachment::$deletions !== (int)$shouldDelete
        || (int)Database::query('SELECT COUNT(*) FROM attachments')->fetchColumn() !== (int)!$shouldDelete
    ) {
        fwrite(STDERR, "deleteAttachment — $name: expected HTTP $expected with matching stored state, got $response.\n");
        $failures++;
    }
}

Database::$connection->exec("ALTER TABLE chats ADD COLUMN chat_number TEXT DEFAULT '1234123412341111'");
Database::$connection->exec('ALTER TABLE chat_members ADD COLUMN id INTEGER DEFAULT 1');
Database::$connection->exec('ALTER TABLE chat_members ADD COLUMN is_muted INTEGER DEFAULT 0');
Database::$connection->exec('ALTER TABLE messages ADD COLUMN quoted_user_id INTEGER');
Database::$connection->exec('ALTER TABLE messages ADD COLUMN quoted_content TEXT');
if (!$legacy) Database::$connection->exec('UPDATE chats SET deleted_at = NULL');
foreach ([
    'attachment-only message' => ['1', 1, 200],
    'no text or attachments' => ['', 1, 400],
    'upload belongs to another sender' => ['1', 2, 409],
    'part of the batch is unavailable' => ['1,2', 1, 409],
] as $name => [$attachmentIds, $owner, $expected]) {
    Database::$connection->exec('DELETE FROM messages; DELETE FROM attachments');
    Database::query("INSERT INTO attachments VALUES (1, 1, ?, NULL, 'pending', NULL)", [$owner]);
    Notification::$previews = [];
    Auth::$viewer = 1;
    Auth::$role = 'user';
    $_POST = ['chat_id' => '1', 'content' => '  ', 'attachment_ids' => $attachmentIds];
    try {
        (new MutationController())->sendMessage();
        $response = 'no response';
        $acknowledged = null;
    } catch (MutationResponse $result) {
        $response = $result->status;
        $acknowledged = $result->payload['message_id'] ?? null;
    }
    $stored = Database::query('SELECT id, content FROM messages')->fetch();
    $upload = Database::query('SELECT message_id, status FROM attachments WHERE id = 1')->fetch();
    $submitted = $expected === 200;
    if ($response !== $expected || ($submitted
        ? (!$stored || $stored->content !== '' || $upload->status !== 'submitted'
            || $upload->message_id !== $stored->id || empty(Notification::$previews[2]) || $acknowledged !== (int)$stored->id)
        : ($stored || $upload->status !== 'pending' || $upload->message_id !== null || Notification::$previews !== []))) {
        $failures++;
        fwrite(STDERR, "sendMessage — $name: expected HTTP $expected with matching stored state, got $response.\n");
    }
}
if ($failures > 0) {
    exit(1);
}
echo ($legacy ? 'Legacy' : 'Current') . " schema: message and attachment mutation checks passed.\n";

if (!$legacy) {
    Database::$connection->exec(<<<'SQL'
        ALTER TABLE users ADD COLUMN email TEXT;
        ALTER TABLE users ADD COLUMN is_banned INTEGER DEFAULT 0;
        ALTER TABLE messages ADD COLUMN bot_name TEXT;
        CREATE TABLE friends (user_id INTEGER, friend_id INTEGER, status TEXT);
        CREATE TABLE notifications (id INTEGER PRIMARY KEY, user_id INTEGER, type TEXT, title TEXT,
            message TEXT, link TEXT, read INTEGER DEFAULT 0, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
        CREATE TABLE thread_replies (id INTEGER PRIMARY KEY, root_id INTEGER, user_id INTEGER, client_key TEXT,
            content TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, edited_at TEXT, deleted_at TEXT,
            original_content_digest TEXT, UNIQUE (root_id, user_id, client_key));
        CREATE TABLE thread_followers (root_id INTEGER, user_id INTEGER, PRIMARY KEY (root_id, user_id));
        CREATE TABLE thread_reply_reactions (reply_id INTEGER, user_id INTEGER, reaction_code TEXT);
        ALTER TABLE attachments ADD COLUMN thread_reply_id INTEGER;
        ALTER TABLE attachments ADD COLUMN deleted_at TEXT;
        ALTER TABLE attachments ADD COLUMN expires_at TEXT;
        INSERT INTO messages VALUES (61, 1, 1, 'Group thread', CURRENT_TIMESTAMP, NULL, NULL, NULL, NULL, NULL);
        INSERT INTO messages VALUES (62, 2, 1, 'Direct thread', CURRENT_TIMESTAMP, NULL, NULL, NULL, NULL, NULL);
        INSERT INTO chat_members (chat_id, user_id) VALUES (2, 2);
        SQL);

    function threadAction(string $action, mixed $root, int $viewer, int $status, array $input = [], bool $csrf = true, ?int $reply = null): array
    {
        Auth::$viewer = $viewer;
        Auth::$csrfValid = $csrf;
        $_POST = $input;
        $_GET = $input;
        try {
            (new MutationController())->$action(['message_id' => $root, 'reply_id' => $reply]);
        } catch (MutationResponse $result) {
            if ($result->status === $status) return $result->payload;
            throw new RuntimeException("$action returned {$result->status}, expected $status.");
        }
        throw new RuntimeException("$action returned no response.");
    }

    $first = threadAction('getThread', '61', 1, 200);
    if (!$first['can_reply'] || $first['root']['content'] !== 'Group thread' || $first['replies'] !== []) {
        throw new RuntimeException('A group member should be able to start a thread.');
    }
    threadAction('setThreadFollow', '61', 1, 200, ['following' => '1']);
    if (!threadAction('getThread', '61', 1, 200)['following'] || threadAction('getThread', '61', 2, 200)['following']) {
        throw new RuntimeException('Following should be scoped to the current account.');
    }
    threadAction('setThreadFollow', '61', 4, 404, ['following' => '1']);
    threadAction('setThreadFollow', '61', 2, 200, ['following' => '1']);
    Database::query('INSERT INTO thread_followers (root_id, user_id) VALUES (61, 4)');
    Database::query("INSERT INTO users (id, username, user_number, is_banned) VALUES
        (5, 'muted-follower', '1000000000000005', 0), (6, 'banned-follower', '1000000000000006', 1)");
    Database::query('INSERT INTO chat_members (chat_id, user_id) VALUES (1, 5), (1, 6)');
    Database::query('INSERT INTO thread_followers (root_id, user_id) VALUES (61, 5), (61, 6)');
    Setting::set('chat_notify_1_5', 'none');
    $input = ['content' => '<b>Plain text</b>', 'client_key' => sprintf('00000000-0000-4000-8000-%012d', 1)];
    Notification::$previews = [];
    $reply = threadAction('replyToThread', '61', 2, 200, $input)['reply'];
    if (array_keys(Notification::$previews) !== [1]) throw new RuntimeException('Only the following account should receive a notification.');
    if (WebPushService::$recipientBatches !== [[1]]
        || !str_ends_with(Notification::$links[1], '?thread=61&reply=' . $reply['id'])) {
        throw new RuntimeException('A new reply must wake eligible followers and link directly to the reply.');
    }
    if (Notification::$previews[1] !== '') {
        $failures++;
        fwrite(STDERR, "A new thread notification must not copy private reply text.\n");
    }
    Database::query("INSERT INTO notifications (id, user_id, type, title, message, link) VALUES
        (1, 1, 'message', 'Ordinary notification', 'Visible ordinary body', '/c/1234-1234-1234-1111'),
        (2, 1, 'message', 'Thread reply', 'Historical private reply preview', '/c/1234-1234-1234-1111?thread=61'),
        (3, 1, 'message', 'Thread reply', 'Inaccessible reply preview', '/c/1234-1234-1234-1111?thread=63')");
    Auth::$viewer = 1;
    try {
        (new MutationNotificationController())->getAll();
    } catch (MutationResponse $result) {
        $notices = $result->payload['notifications'];
        if (array_column($notices, 'id') !== [2, 1] || array_column($notices, 'message') !== ['', 'Visible ordinary body']) {
            $failures++;
            fwrite(STDERR, "The inbox must hide inaccessible threads and redact historical thread previews.\n");
        }
    }
    Database::query('DELETE FROM thread_followers WHERE root_id = 61 AND user_id IN (5, 6)');
    Database::query('DELETE FROM chat_members WHERE chat_id = 1 AND user_id IN (5, 6)');
    Database::query('DELETE FROM users WHERE id IN (5, 6)');
    Notification::$previews = [];
    $retry = threadAction('replyToThread', '61', 2, 200, $input)['reply'];
    $loaded = threadAction('getThread', '61', 1, 200)['replies'];
    if ($reply !== $retry || count($loaded) !== 1 || $loaded[0]['id'] !== $reply['id']
        || $reply['content'] !== $input['content'] || isset($reply['email']) || Notification::$previews !== []
        || WebPushService::$recipientBatches !== [[1]]) {
        throw new RuntimeException('The thread should keep exactly one reply when a request is retried.');
    }
    Database::query("INSERT INTO attachments (id, chat_id, user_id, status) VALUES (71, 1, 2, 'pending')");
    $fileReply = threadAction('replyToThread', '61', 2, 200, [
        'content' => '',
        'attachment_ids' => '71',
        'client_key' => '00000000-0000-4000-8000-000000000071',
    ])['reply'];
    if (WebPushService::$storeLocksDuringPush !== [false, false] || WebPushService::$recipientBatches !== [[1], [1]]) {
        throw new RuntimeException('An attachment reply must release its transaction and storage lock before waking its followers.');
    }
    Database::query("UPDATE messages SET created_at = '2000-01-01 00:00:00' WHERE id = 61");
    Auth::$viewer = 2;
    $_POST = ['attachment_id' => '71'];
    try {
        (new MutationController())->deleteAttachment();
    } catch (MutationResponse $result) {
        if ($result->status !== 200 || Database::query('SELECT 1 FROM attachments WHERE id = 71')->fetchColumn() !== false) {
            $failures++;
            fwrite(STDERR, "The attachment deletion window must start at the reply, even for an old root.\n");
        }
    }
    Database::query('DELETE FROM attachments WHERE id = 71');
    Database::query('UPDATE messages SET created_at = CURRENT_TIMESTAMP WHERE id = 61');
    Database::query('DELETE FROM thread_replies WHERE id = ?', [$fileReply['id']]);
    $replyId = (int)$reply['id'];
    $edited = ['content' => 'Updated reply <b>text</b>'];
    $byAuthor = threadAction('getThread', '61', 2, 200)['replies'][0];
    if (($byAuthor['can_edit'] ?? false) !== true || ($byAuthor['can_delete'] ?? false) !== true
        || ($loaded[0]['can_edit'] ?? true) !== false || ($loaded[0]['can_delete'] ?? true) !== false) {
        throw new RuntimeException('Each reply should advertise only the actions its viewer may perform.');
    }
    threadAction('editThreadReply', '61', 0, 401, $edited, reply: $replyId);
    threadAction('editThreadReply', '61', 2, 403, $edited, false, $replyId);
    threadAction('editThreadReply', '61', 4, 404, $edited, reply: $replyId);
    threadAction('editThreadReply', '62', 2, 404, $edited, reply: $replyId);
    threadAction('editThreadReply', '61', 1, 403, $edited, reply: $replyId);
    threadAction('editThreadReply', '61', 2, 400, ['content' => ' '], reply: $replyId);
    threadAction('deleteThreadReply', '61', 1, 403, reply: $replyId);
    $edit = threadAction('editThreadReply', '61', 2, 200, $edited, reply: $replyId);
    if ($edit['reply']['content'] !== $edited['content'] || empty($edit['reply']['edited_at'])
        || threadAction('replyToThread', '61', 2, 200, $input)['reply']['content'] !== $edited['content']) {
        throw new RuntimeException('Editing must preserve a reply and acknowledge the original send retry once.');
    }
    $refreshed = threadAction('getThread', '61', 1, 200, ['after' => (string)$replyId, 'refresh' => (string)$replyId]);
    if (($refreshed['refreshed'][0]['content'] ?? null) !== $edited['content']) {
        throw new RuntimeException('A mounted thread should be able to refresh the edited reply.');
    }
    threadAction('getThread', '61', 1, 400, ['refresh' => implode(',', range(1, 41))]);
    threadAction('getThread', '61', 1, 400, ['refresh' => '1,invalid']);
    Setting::$overrides['group_edit_window_1'] = 'never';
    threadAction('editThreadReply', '61', 2, 403, $edited, reply: $replyId);
    Auth::$role = 'admin';
    threadAction('editThreadReply', '61', 1, 200, $edited, reply: $replyId);
    threadAction('editThreadReply', '61', 4, 404, $edited, reply: $replyId);
    Auth::$role = 'user';
    unset(Setting::$overrides['group_edit_window_1']);
    $removedInput = ['content' => 'Reply to remove', 'client_key' => '00000000-0000-4000-8000-000000000003'];
    $removedId = threadAction('replyToThread', '61', 2, 200, $removedInput)['reply']['id'];
    threadAction('deleteThreadReply', '61', 2, 403, csrf: false, reply: $removedId);
    threadAction('deleteThreadReply', '61', 2, 200, reply: $removedId);
    threadAction('deleteThreadReply', '61', 2, 200, reply: $removedId);
    threadAction('getThread', '61', 2, 404, ['reply' => (string)$removedId]);
    threadAction('replyToThread', '61', 2, 409, $removedInput);
    $refreshed = threadAction('getThread', '61', 1, 200, ['after' => (string)$removedId, 'refresh' => (string)$removedId]);
    if (($refreshed['refreshed'] ?? null) !== [] || Database::query('SELECT content FROM thread_replies WHERE id = ?', [$removedId])->fetchColumn() !== '') {
        throw new RuntimeException('Deleting must scrub reply text and keep it out of thread refresh results.');
    }
    if (Attachment::$expiredReplyAttachments !== [$removedId]) {
        throw new RuntimeException('Deletion must schedule attachment cleanup once per reply.');
    }
    Database::query('DELETE FROM thread_replies WHERE id = ?', [$removedId]);
    for ($id = $replyId + 1; $id <= $replyId + 42; $id++) {
        Database::query('INSERT INTO thread_replies (id, root_id, user_id, client_key, content) VALUES (?, ?, ?, ?, ?)',
            [$id, 61, 2, "fixture-$id", 'Newer reply']);
    }
    $latest = threadAction('getThread', '61', 1, 200);
    if (!$latest['has_older'] || in_array($replyId, array_column($latest['replies'], 'id'), true)) {
        throw new RuntimeException('The focused reply must be older than the default page.');
    }
    $focused = threadAction('getThread', '61', 1, 200, ['reply' => (string)$replyId]);
    if (array_column($focused['replies'], 'id') !== [$replyId] || $focused['has_older']) {
        throw new RuntimeException('Opening a reply link must load the requested reply even outside the default page.');
    }
    threadAction('getThread', '62', 2, 404, ['reply' => (string)$replyId]);
    threadAction('getThread', '61', 4, 404, ['reply' => (string)$replyId]);
    threadAction('getThread', '61', 1, 400, ['reply' => ['invalid']]);
    threadAction('getThread', '61', 1, 400, ['reply' => (string)$replyId, 'after' => '0']);
    threadAction('replyToThread', '61', 1, 403, $input, false);
    threadAction('replyToThread', '61', 2, 400, ['content' => ['no']] + $input);
    threadAction('getThread', '61', 4, 404);
    threadAction('getThread', '61', 0, 401);
    threadAction('getThread', ['61'], 1, 400);
    threadAction('replyToThread', '61', 4, 404, $input);
    threadAction('replyToThread', '62', 2, 403, $input);
    Database::query("INSERT INTO friends VALUES (1, 2, 'accepted')");
    threadAction('replyToThread', '62', 2, 200, $input);
    Database::query('UPDATE users SET is_banned = 1 WHERE id = 1');
    threadAction('replyToThread', '62', 2, 403, $input);
    Database::query('UPDATE chat_members SET is_muted = 1 WHERE chat_id = 1 AND user_id = 2');
    threadAction('replyToThread', '61', 2, 403, $input);
    Database::query('DELETE FROM chat_members WHERE chat_id = 1 AND user_id = 2');
    threadAction('getThread', '61', 2, 404);
    Database::query('UPDATE chats SET deleted_at = CURRENT_TIMESTAMP WHERE id = 1');
    Auth::$viewer = 1;
    try {
        (new MutationNotificationController())->getAll();
    } catch (MutationResponse $result) {
        if (array_column($result->payload['notifications'], 'id') !== [1]) {
            $failures++;
            fwrite(STDERR, "Archiving a conversation must hide saved notifications for its threads.\n");
        }
    }
    threadAction('getThread', '61', 1, 404);
    threadAction('replyToThread', '61', 1, 404, $input);
    if ($failures > 0) exit(1);
    echo "Thread reply authorization, direct-message restrictions and retry checks passed.\n";

    Database::query('UPDATE chats SET deleted_at = NULL WHERE id = 1');
    Database::query("INSERT INTO users (id, username, user_number) VALUES (3, 'carole', '1000000000000003')");
    Database::query('INSERT INTO chat_members (chat_id, user_id) VALUES (1, 2)');
    $mode = ['chat_id' => '1', 'mode' => 'none'];
    threadAction('setConversationNotifications', '61', 4, 404, $mode);
    threadAction('setConversationNotifications', '61', 2, 403, $mode, false);
    threadAction('setConversationNotifications', '61', 2, 400, ['mode' => ['none']] + $mode);
    threadAction('setConversationNotifications', '61', 2, 200, $mode);
    Notification::$previews = [];
    $_POST = ['chat_id' => '1', 'content' => 'A normal message'];
    Auth::$viewer = 1;
    try {
        (new MutationController())->sendMessage();
    } catch (MutationResponse $result) {
        if ($result->status !== 200) throw $result;
    }
    if (isset(Notification::$previews[2]) || !isset(Notification::$previews[3])) {
        throw new RuntimeException('A muted conversation should suppress its message notifications for that account.');
    }
    threadAction('setConversationNotifications', '61', 2, 200, ['mode' => 'mentions'] + $mode);
    Auth::$viewer = 1;
    foreach (['No mention' => false, 'Hello @bruno' => true] as $text => $expectsNotification) {
        Notification::$previews = [];
        $_POST = ['chat_id' => '1', 'content' => $text];
        try {
            (new MutationController())->sendMessage();
        } catch (MutationResponse $result) {
            if ($result->status !== 200) throw $result;
        }
        if (isset(Notification::$previews[2]) !== $expectsNotification) {
            throw new RuntimeException('The mentions-only conversation setting did not match the addressed recipient.');
        }
    }
    echo "Conversation notification settings passed.\n";

    Database::query('UPDATE users SET is_banned = CASE WHEN id = 1 THEN 0 ELSE 1 END');
    Database::query('UPDATE chat_members SET is_muted = 0');
    foreach ([
        [' /hasard membres ', 1, 1, true, 200, ['🎲 alice']],
        ['/RANDOM members', 1, 1, true, 200, ['🎲 alice']],
        ['/random red, blue', 1, 1, true, 200, ['🎲 red', '🎲 blue']],
        ['/hasard rouge, , bleu', 1, 1, true, 200, ['🎲 rouge', '🎲 bleu']],
        ['/hasard , 0, ', 1, 1, true, 200, ['🎲 0']],
        ['/randomize red, blue', 1, 1, true, 200, ['/randomize red, blue']],
        ['/random', 1, 1, true, 400, 'random_usage'],
        ['/hasard , , ', 1, 1, true, 400, 'random_usage'],
        ['/random members', 1, 4, true, 403, null],
        ['/hasard membres', 1, 1, false, 403, null],
    ] as [$command, $chatId, $viewer, $csrfValid, $expectedStatus, $expected]) {
        Database::query('DELETE FROM messages');
        Auth::$viewer = $viewer;
        Auth::$csrfValid = $csrfValid;
        Notification::$previews = [];
        $_POST = ['chat_id' => (string)$chatId, 'content' => $command];
        try {
            (new MutationController())->sendMessage();
            throw new LogicException('Expected a send response.');
        } catch (MutationResponse $result) {
            $stored = Database::query('SELECT content FROM messages')->fetchAll(PDO::FETCH_COLUMN);
            if ($result->status !== $expectedStatus
                || ($expectedStatus === 200 && (count($stored) !== 1 || !in_array($stored[0], $expected, true)))
                || ($expectedStatus === 200 && ($result->payload['random_result'] ?? null)
                    !== (str_starts_with($stored[0], '🎲 ') ? $stored[0] : null))
                || ($expectedStatus !== 200 && ($stored !== [] || Notification::$previews !== []))
                || (is_string($expected) && ($result->payload['error'] ?? null) !== $expected)
            ) {
                throw new RuntimeException("Unexpected draw result for $command, received HTTP {$result->status}.");
            }
        }
    }

    Database::query('UPDATE users SET is_banned = 0 WHERE id = 2');
    Auth::$viewer = 1;
    Auth::$csrfValid = true;
    $_POST = ['chat_id' => '2', 'content' => '/random members'];
    try {
        (new MutationController())->sendMessage();
        throw new LogicException('Expected a send response.');
    } catch (MutationResponse $result) {
        if ($result->status !== 400 || ($result->payload['error'] ?? null) !== 'random_members_group_only'
            || Database::query('SELECT COUNT(*) FROM messages')->fetchColumn() !== 0
        ) {
            throw new RuntimeException('Member draws are limited to groups.');
        }
    }
    $_POST['content'] = '/random tea, coffee';
    try {
        (new MutationController())->sendMessage();
        throw new LogicException('Expected a send response.');
    } catch (MutationResponse $result) {
        if ($result->status !== 200 || !in_array($result->payload['random_result'] ?? null, ['🎲 tea', '🎲 coffee'], true)) {
            throw new RuntimeException('Direct conversations support draws from supplied choices.');
        }
    }
    echo "Random draws use eligible members and supplied choices without changing ordinary messages.\n";
}
