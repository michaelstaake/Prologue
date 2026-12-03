<?php

declare(strict_types=1);

require_once __DIR__ . '/../public_html/app/core/Controller.php';
require_once __DIR__ . '/../public_html/app/core/Model.php';
require_once __DIR__ . '/../public_html/app/models/Chat.php';
require_once __DIR__ . '/../public_html/app/models/User.php';
require_once __DIR__ . '/../public_html/app/controllers/HomeController.php';

final class FollowedThreadResponse extends RuntimeException
{
    public function __construct(public int $status) {}
}

final class Auth
{
    public static int $viewer = 1;

    public static function requireAuth(): object
    {
        if (self::$viewer === 0) {
            throw new FollowedThreadResponse(401);
        }
        return (object)['id' => self::$viewer];
    }

    public static function user(): object
    {
        return self::requireAuth();
    }
}

final class ErrorHandler
{
    public static function abort(int $status, string $message): never
    {
        throw new FollowedThreadResponse($status);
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

final class FollowedThreadFixture extends HomeController
{
    public string $html = '';

    protected function view($view, $data = []): void
    {
        extract($data);
        ob_start();
        try {
            require __DIR__ . '/../public_html/app/views/' . $view . '.php';
            $this->html = ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}

function base_url(string $path): string
{
    return 'https://causette.test/community' . $path;
}

function followedPage(int $viewer, array $query = [], int $expected = 200): string
{
    Auth::$viewer = $viewer;
    $_GET = $query;
    $controller = new FollowedThreadFixture();
    try {
        if (!is_callable([$controller, 'followedThreads'])) {
            throw new FollowedThreadResponse(404);
        }
        $controller->followedThreads();
        $status = 200;
    } catch (FollowedThreadResponse $response) {
        $status = $response->status;
    }
    if ($status !== $expected) {
        throw new RuntimeException("Expected the followed-threads page to return $expected, got $status.");
    }
    return $controller->html;
}

function threadIds(string $html): array
{
    preg_match_all('~href="https://causette\.test/community/c/[\d-]+\?thread=(\d+)"~', $html, $matches);
    return array_map('intval', $matches[1]);
}

Database::$connection = new PDO('sqlite::memory:', options: [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
]);
Database::$connection->exec(<<<'SQL'
    CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, email TEXT);
    CREATE TABLE chats (id INTEGER PRIMARY KEY, type TEXT, chat_number TEXT, title TEXT, deleted_at TEXT);
    CREATE TABLE chat_members (chat_id INTEGER, user_id INTEGER, joined_at TEXT DEFAULT CURRENT_TIMESTAMP,
                               PRIMARY KEY (chat_id, user_id));
    CREATE TABLE messages (id INTEGER PRIMARY KEY, chat_id INTEGER, user_id INTEGER, content TEXT,
                           created_at TEXT DEFAULT CURRENT_TIMESTAMP, bot_name TEXT);
    CREATE TABLE thread_followers (root_id INTEGER, user_id INTEGER, PRIMARY KEY (root_id, user_id));
    INSERT INTO users VALUES (1, 'alice', 'alice@example.test'), (2, 'bruno', 'bruno@example.test'),
                             (3, 'carole', 'carole@example.test');
    INSERT INTO chats VALUES (1, 'group', '1234567890123456', '<strong>Team</strong>', NULL),
                             (2, 'personal', '2234567890123456', NULL, NULL),
                             (3, 'group', '3234567890123456', 'Archive', CURRENT_TIMESTAMP),
                             (4, 'group', '4234567890123456', 'Removed', NULL);
    INSERT INTO chat_members (chat_id, user_id) VALUES (1, 1), (1, 2), (2, 1), (2, 2), (3, 1), (4, 2);
    INSERT INTO messages (id, chat_id, user_id, content) VALUES (51, 1, 3, '<b>Top thread</b>'),
        (52, 2, 1, 'Hello @[2000000000000000|bruno]'), (53, 3, 1, 'Archived conversation'),
        (54, 4, 2, 'Former conversation'), (55, 1, 2, 'Followed by another account');
    INSERT INTO thread_followers VALUES (51, 1), (52, 1), (53, 1), (54, 1), (55, 2), (56, 1);
    SQL);

\Causette\Localization\Locale::initializeForAccount('en', 'en');
$first = followedPage(1);
if (threadIds($first) !== [52, 51]
    || !str_contains($first, '&lt;b&gt;Top thread&lt;/b&gt;')
    || !str_contains($first, '&lt;strong&gt;Team&lt;/strong&gt;')
    || !str_contains($first, 'Hello @bruno')
    || str_contains($first, '@example.test')
    || str_contains($first, '<b>Top thread</b>')) {
    throw new RuntimeException('The mounted list must show only entitled threads with escaped previews.');
}
if (threadIds(followedPage(2)) !== [55] || threadIds(followedPage(3)) !== []) {
    throw new RuntimeException('The followed thread list must belong to the current account.');
}
followedPage(0, expected: 401);
followedPage(1, ['before' => ['51']], 400);
Database::query('DELETE FROM chat_members WHERE chat_id = 1 AND user_id = 1');
if (threadIds(followedPage(1)) !== [52]) {
    throw new RuntimeException('Removing a member must immediately remove their access from the list.');
}
Database::query('DELETE FROM thread_followers WHERE root_id = 52 AND user_id = 1');
if (threadIds(followedPage(1)) !== []) {
    throw new RuntimeException('An unfollowed thread must no longer appear in the list.');
}
for ($id = 100; $id < 145; ++$id) {
    Database::query('INSERT INTO messages (id, chat_id, user_id, content) VALUES (?, 2, 2, ?)', [$id, 'Page fixture']);
    Database::query('INSERT INTO thread_followers VALUES (?, 1)', [$id]);
}
$page = followedPage(1);
$firstIds = threadIds($page);
$boundary = end($firstIds);
if (count($firstIds) !== 20 || $firstIds[0] !== 144 || !str_contains($page, '?before=' . $boundary)) {
    throw new RuntimeException('The first page needs a bounded result and a stable cursor.');
}
$olderIds = threadIds(followedPage(1, ['before' => (string)$boundary]));
if (count($olderIds) !== 20 || $olderIds[0] !== $boundary - 1 || array_intersect($firstIds, $olderIds) !== []) {
    throw new RuntimeException('The older page must not repeat or skip threads at the cursor boundary.');
}
echo "Followed thread access, mounted links, safe rendering and pagination passed.\n";
