<?php

declare(strict_types=1);

require __DIR__ . '/../public_html/app/core/Controller.php';
require __DIR__ . '/../public_html/app/controllers/ChatController.php';

final class UnreadResponse extends RuntimeException
{
    public function __construct(public int $status, public array $payload = []) {}
}

final class UnreadController extends ChatController
{
    protected function json($data, $status = 200): never
    {
        throw new UnreadResponse($status, $data);
    }
}

final class Auth
{
    public static int $viewer = 1;
    public static bool $csrf = true;

    public static function requireAuth(): object
    {
        if (self::$viewer === 0) throw new UnreadResponse(401);
        return (object) ['id' => self::$viewer];
    }

    public static function user(): object
    {
        return self::requireAuth();
    }

    public static function csrfValidate(): void
    {
        if (!self::$csrf) throw new UnreadResponse(403);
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

function unreadCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

Database::$connection = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
Database::$connection->exec("CREATE TABLE chats (id INTEGER PRIMARY KEY, deleted_at TEXT);
    CREATE TABLE chat_members (chat_id INTEGER, user_id INTEGER, last_seen_message_id INTEGER, manually_unread INTEGER DEFAULT 0,
        PRIMARY KEY (chat_id, user_id));
    INSERT INTO chats VALUES (10, NULL), (20, '2026-12-01');
    INSERT INTO chat_members VALUES (10, 1, 120, 0), (10, 2, 120, 0), (20, 1, 200, 0);");
$controller = new UnreadController();
$mark = static function (mixed $chatId, int $userId = 1, bool $csrf = true) use ($controller): UnreadResponse {
    Auth::$viewer = $userId;
    Auth::$csrf = $csrf;
    $_POST = ['chat_id' => $chatId];
    try {
        $controller->markConversationUnread();
    } catch (UnreadResponse $response) {
        return $response;
    }
    throw new RuntimeException('No unread response captured.');
};
$membership = static fn(int $chat, int $user): array => Database::query(
    'SELECT * FROM chat_members WHERE chat_id = ? AND user_id = ?', [$chat, $user],
)->fetch(PDO::FETCH_ASSOC);

unreadCheck($mark('10', 0)->status === 401, 'Sign-in is required.');
unreadCheck($mark('10', 1, false)->status === 403, 'A verified form token is required.');
unreadCheck($mark(['10'])->status === 400, 'A non-scalar ID must be refused.');
unreadCheck($mark('10', 3)->status === 404, 'An outsider cannot mark an active conversation.');
unreadCheck($mark('20')->status === 404 && $membership(20, 1)['manually_unread'] === 0, 'Archived conversations cannot be marked.');
unreadCheck($mark('10')->payload === ['manually_unread' => true], 'A member can mark a conversation unread.');
unreadCheck($mark('10')->status === 200, 'A repeated mark is successful.');
unreadCheck($membership(10, 1)['manually_unread'] === 1 && $membership(10, 1)['last_seen_message_id'] === 120,
    'The marker does not rewind the message cursor.');
unreadCheck($membership(10, 2)['manually_unread'] === 0, 'Another member keeps their read state.');

$advance = new ReflectionMethod(ChatController::class, 'markChatSeenUpToMessageId');
$advance->invoke($controller, 10, 1, 130);
unreadCheck($membership(10, 1)['manually_unread'] === 1 && $membership(10, 1)['last_seen_message_id'] === 130,
    'A background cursor advance keeps the manual marker.');
$advance->invoke($controller, 10, 1, 125, true);
unreadCheck($membership(10, 1)['manually_unread'] === 0 && $membership(10, 1)['last_seen_message_id'] === 130,
    'Opening the conversation clears the marker and preserves the latest read cursor.');
$mark('10');
$advance->invoke($controller, 10, 1, 0, true);
unreadCheck($membership(10, 1)['manually_unread'] === 0, 'Opening an empty conversation also clears the marker.');
Database::query('DELETE FROM chat_members WHERE chat_id = 10 AND user_id = 1');
unreadCheck($mark('10')->status === 404, 'Removed members no longer have unread access.');
echo "Conversation unread state passed\n";
