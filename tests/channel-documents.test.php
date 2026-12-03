<?php

declare(strict_types=1);

require_once __DIR__ . '/../public_html/app/core/Model.php';
require_once __DIR__ . '/../public_html/app/models/Chat.php';
require_once __DIR__ . '/../public_html/app/core/Controller.php';
require_once __DIR__ . '/../public_html/app/controllers/ChatController.php';

final class Auth
{
    public static ?int $viewer = null;

    public static function requireAuth(): object
    {
        if (self::$viewer === null) {
            throw new LogicException('Authentication required.');
        }
        return (object)['id' => self::$viewer];
    }
}

final class Database
{
    public static PDO $connection;

    public static function query(string $sql, array $parameters = []): PDOStatement
    {
        $statement = self::$connection->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }
}

final class ChannelDocumentsResponse extends ChatController
{
    public int $status;
    public array $data;

    protected function json($data, $status = 200): void
    {
        $this->status = $status;
        $this->data = $data;
    }
}

function assertChannelDocuments(bool $expected, string $failure): void
{
    if (!$expected) {
        throw new RuntimeException($failure);
    }
}

function channelDocuments(int $viewer, int $chatId, ?string $before = null): ChannelDocumentsResponse
{
    Auth::$viewer = $viewer;
    $_GET = $before === null ? [] : ['before' => $before];
    $response = new ChannelDocumentsResponse();
    $response->getChannelDocuments(['chat_id' => (string)$chatId]);
    return $response;
}

$connection = new Pdo\Sqlite('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
$connection->createFunction('UTC_TIMESTAMP', static fn(): string => '2026-12-01 10:00:00');
Database::$connection = $connection;
Database::$connection->exec("CREATE TABLE chats (id INTEGER PRIMARY KEY, type TEXT, non_member_visibility TEXT, deleted_at TEXT);
    CREATE TABLE chat_members (chat_id INTEGER, user_id INTEGER);
    CREATE TABLE messages (id INTEGER PRIMARY KEY, chat_id INTEGER);
    CREATE TABLE thread_replies (id INTEGER PRIMARY KEY, root_id INTEGER, deleted_at TEXT);
    CREATE TABLE attachments (id INTEGER PRIMARY KEY, chat_id INTEGER, message_id INTEGER, original_name TEXT,
        status TEXT, deleted_at TEXT, expires_at TEXT);
    INSERT INTO chats VALUES (1, 'group', 'none', NULL), (2, 'group', 'public', NULL), (3, 'personal', 'none', NULL),
        (4, 'group', 'public', '2026-11-30 10:00:00');
    INSERT INTO chat_members VALUES (1, 101), (3, 101), (4, 101);
    INSERT INTO messages VALUES (101, 1), (102, 2), (103, 3), (104, 4);
    INSERT INTO attachments VALUES (1, 1, 101, 'Pending.pdf', 'pending', NULL, NULL),
        (2, 1, 101, 'Expired.pdf', 'submitted', NULL, '2026-12-01 10:00:00'),
        (3, 1, 101, 'Deleted.pdf', 'submitted', '2026-12-01 09:00:00', NULL),
        (4, 1, 102, 'Mismatched message.pdf', 'submitted', NULL, NULL),
        (5, 2, 102, 'Public.pdf', 'submitted', NULL, NULL),
        (6, 3, 103, 'Private message.pdf', 'submitted', NULL, NULL),
        (7, 4, 104, 'Deleted group.pdf', 'submitted', NULL, NULL)");

for ($id = 10; $id <= 51; $id++) {
    Database::query("INSERT INTO attachments VALUES (?, 1, 101, ?, 'submitted', NULL, NULL)", [$id, 'File ' . $id . '.pdf']);
}
Database::$connection->exec("ALTER TABLE attachments ADD COLUMN thread_reply_id INTEGER");

try {
    (new ChannelDocumentsResponse())->getChannelDocuments(['chat_id' => '1']);
    throw new RuntimeException('An anonymous request reached the channel inventory.');
} catch (LogicException $exception) {
    assertChannelDocuments($exception->getMessage() === 'Authentication required.', 'Authentication is required before listing files.');
}

$first = channelDocuments(101, 1);
assertChannelDocuments($first->status === 200 && $first->data['count'] === 42 && count($first->data['documents']) === 40,
    'Only live attachments linked to channel messages contribute to the total and limit.');
assertChannelDocuments($first->data['documents'][0] === ['message_id' => 101, 'name' => 'File 51.pdf'],
    'The response needs only the escaped-on-render file name and its parent message identity.');
$second = channelDocuments(101, 1, (string)$first->data['next_before']);
assertChannelDocuments($second->status === 200 && array_column($second->data['documents'], 'name') === ['File 11.pdf', 'File 10.pdf']
    && $second->data['next_before'] === null, 'The next request loads the remaining live files with no gaps or duplicate rows.');

foreach ([channelDocuments(102, 1), channelDocuments(101, 3), channelDocuments(101, 4), channelDocuments(101, 1, 'bad')] as $denied) {
    assertChannelDocuments($denied->status === 404 && !isset($denied->data['documents']), 'Unavailable channels and invalid cursors disclose no inventory.');
}
$public = channelDocuments(102, 2);
assertChannelDocuments($public->status === 200 && $public->data['documents'] === [['message_id' => 102, 'name' => 'Public.pdf']],
    'A public reader can list attachments already visible in that channel timeline.');
Database::$connection->exec("INSERT INTO thread_replies VALUES (10, 102, NULL), (11, 102, '2026-12-01 09:00:00');
    INSERT INTO attachments VALUES (52, 2, 102, 'Private reply.pdf', 'submitted', NULL, NULL, 10),
        (53, 2, 102, 'Removed reply.pdf', 'submitted', NULL, NULL, 11);
    INSERT INTO chat_members VALUES (2, 101)");
$memberPage = channelDocuments(101, 2)->data;
assertChannelDocuments($memberPage['count'] === 2
    && $memberPage['documents'][0] === ['message_id' => 102, 'name' => 'Private reply.pdf', 'thread_reply_id' => 10],
    'Members can reach an active reply attachment, but deleted replies stay out of the list.');
assertChannelDocuments(channelDocuments(102, 2)->data === $public->data,
    'Reply file names and counts are private even when the channel timeline is public.');
Database::query('DELETE FROM chat_members WHERE chat_id = 1 AND user_id = 101');
assertChannelDocuments(channelDocuments(101, 1, '12')->status === 404, 'Removing a member revokes access even when a cursor was already issued.');

echo "Channel document permissions, storage lifecycle and pagination passed.\n";
