<?php

declare(strict_types=1);

final class DraftReply extends RuntimeException
{
    public function __construct(int $status, public readonly array $body = [])
    {
        parent::__construct('', $status);
    }
}

final class ErrorHandler
{
    public static function abort(int $status, string $message, array $context = []): never
    {
        throw new DraftReply($status);
    }
}

final class RateLimiter
{
    public static function enforceApiLimit(string $route, string $method): void {}
}

class Controller
{
    protected function json($data, $status = 200): never
    {
        throw new DraftReply($status, $data);
    }
}

final class Auth
{
    public static ?int $account = 1;

    public static function requireAuth(): object
    {
        if (self::$account === null) {
            throw new DraftReply(302);
        }
        return (object)['id' => self::$account];
    }

    public static function csrfValidate(): void
    {
        if (($_POST['csrf_token'] ?? null) !== 'fixture-csrf') {
            throw new DraftReply(419);
        }
    }
}

final class Database
{
    public static PDO $db;

    public static function getInstance(): PDO
    {
        return self::$db;
    }

    public static function query(string $sql, array $parameters): PDOStatement
    {
        // The fast fixture uses SQLite. InnoDB locking and cascades are covered by the database fixture.
        $statement = self::$db->prepare(preg_replace('/ FOR UPDATE$/', '', $sql));
        $statement->execute($parameters);
        return $statement;
    }
}

$app = __DIR__ . '/../public_html/';
require_once $app . 'app/core/Locale.php';
require_once $app . 'app/core/Router.php';
require_once $app . 'app/controllers/ChatController.php';

$router = new Router();
preg_match_all(
    "~[$]r->(get|post)\\('/chat/\\{chat_id\\}/draft', '([^']+)'\\);~",
    file_get_contents($app . 'index.php'),
    $routes,
    PREG_SET_ORDER,
);
$router->group('/api', static function (Router $router) use ($routes): void {
    foreach ($routes as [, $method, $action]) {
        $router->$method('/chat/{chat_id}/draft', $action);
    }
});

Database::$db = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
]);
Database::$db->exec('CREATE TABLE chats (id INTEGER PRIMARY KEY, deleted_at TEXT);
    CREATE TABLE chat_members (id INTEGER PRIMARY KEY, chat_id INTEGER, user_id INTEGER, UNIQUE (chat_id, user_id));
    CREATE TABLE chat_drafts (member_id INTEGER PRIMARY KEY, text TEXT NOT NULL, revision INTEGER NOT NULL);
    INSERT INTO chats VALUES (10, NULL), (11, NULL), (12, NULL);
    INSERT INTO chat_members VALUES (1, 10, 1), (2, 10, 2), (3, 11, 1), (4, 12, 1)');

function requestDraft(
    Router $router,
    string $method,
    int|string $conversation,
    array $post = [],
    ?string $csrf = 'fixture-csrf',
    ?string $tabAccount = '1',
): DraftReply {
    $_SERVER['REQUEST_METHOD'] = $method;
    if ($tabAccount === null) {
        unset($_SERVER['HTTP_X_CAUSETTE_DRAFT_ACCOUNT']);
    } else {
        $_SERVER['HTTP_X_CAUSETTE_DRAFT_ACCOUNT'] = $tabAccount;
    }
    $_POST = $post + ['csrf_token' => $csrf];
    try {
        $router->dispatch('/api/chat/' . $conversation . '/draft');
    } catch (DraftReply $reply) {
        return $reply;
    }
    throw new RuntimeException('Expected the route to terminate with a response.');
}

function checkDraft(DraftReply $reply, int $status, ?array $body, string $scenario): void
{
    if ($reply->getCode() !== $status || ($body !== null && $reply->body !== $body)) {
        throw new RuntimeException($scenario . ' returned status ' . $reply->getCode() . ' and ' . json_encode($reply->body));
    }
}

function draft(string $text, int $revision): array
{
    return ['text' => $text, 'revision' => $revision];
}

checkDraft(requestDraft($router, 'GET', 10), 200, draft('', 0), 'The member can fetch an initially empty draft');
$text = "  Brouillon privé\n<unfinished> 🙂  ";
checkDraft(requestDraft($router, 'POST', 10, draft($text, 0)), 200, draft($text, 1), 'The member can save exact text');
checkDraft(requestDraft($router, 'GET', 10), 200, draft($text, 1), 'A second request sees the saved revision');
checkDraft(requestDraft($router, 'GET', 11), 200, draft('', 0), 'The same member has a separate draft per conversation');

Auth::$account = 2;
checkDraft(requestDraft($router, 'GET', 10), 403, ['error' => 'draft_account_changed'], 'A stale tab cannot fetch drafts after an account switch');
checkDraft(requestDraft($router, 'POST', 10, draft('Stale tab', 0)), 403, ['error' => 'draft_account_changed'], 'A stale tab cannot write to the active account');
checkDraft(requestDraft($router, 'GET', 10, tabAccount: '2'), 200, draft('', 0), 'Members of the same conversation have separate drafts');
checkDraft(requestDraft($router, 'POST', 10, draft('Other draft', 0) + ['user_id' => '1'], tabAccount: '2'), 200,
    draft('Other draft', 1), 'A member can only save a draft for the session account');
checkDraft(requestDraft($router, 'GET', 11, tabAccount: '2'), 404, null, 'Outsiders cannot read drafts');
checkDraft(requestDraft($router, 'POST', 11, draft('Outsider', 0), tabAccount: '2'), 404, null, 'Outsiders cannot write drafts');
Auth::$account = null;
checkDraft(requestDraft($router, 'GET', 10), 302, null, 'Signed-out clients need to reauthenticate');
checkDraft(requestDraft($router, 'POST', 10, draft('Signed-out', 1)), 302, null, 'Signed-out clients cannot write drafts');
Auth::$account = 1;
checkDraft(requestDraft($router, 'POST', 10, draft('Invalid request', 1), csrf: null), 419, null, 'POST requires CSRF');
checkDraft(requestDraft($router, 'GET', 10, tabAccount: null), 403, ['error' => 'draft_account_changed'], 'The originating account is required');

checkDraft(requestDraft($router, 'POST', 10, draft('Stale text', 0)), 409, draft($text, 1), 'A stale writer receives the current state');
checkDraft(requestDraft($router, 'POST', 10, draft('', 1)), 200, draft('', 2), 'Clearing advances the revision');
checkDraft(requestDraft($router, 'POST', 10, draft($text, 1)), 409, draft('', 2), 'A stale save cannot restore a cleared draft');
checkDraft(requestDraft($router, 'POST', 12, draft('', 0)), 200, draft('', 1), 'Clearing an empty draft also records a revision');
checkDraft(requestDraft($router, 'POST', 12, draft($text, 0)), 409, draft('', 1), 'A stale initial save cannot restore a cleared draft');

$maxText = str_repeat('🙂', 16384);
checkDraft(requestDraft($router, 'POST', 10, draft($maxText, 2)), 200, draft($maxText, 3), 'The full Unicode message limit is accepted');
foreach ([
    draft($maxText . 'a', 3), draft("\xFF", 3), ['text' => [], 'revision' => 3],
    ['text' => $text, 'revision' => '-1'], ['text' => $text, 'revision' => '1.5'],
    ['text' => $text, 'revision' => []], ['text' => $text],
] as $invalid) {
    checkDraft(requestDraft($router, 'POST', 10, $invalid), 400, null, 'Invalid input is rejected');
}
checkDraft(requestDraft($router, 'POST', 999, draft($text, 0)), 404, null, 'A missing conversation returns the access denial');
checkDraft(requestDraft($router, 'POST', '10ab', draft($text, 3)), 404, null, 'A malformed conversation identifier is rejected');
Database::$db->exec("UPDATE chats SET deleted_at = '2026-11-28' WHERE id = 10");
checkDraft(requestDraft($router, 'GET', 10), 404, null, 'An archived conversation no longer exposes its draft');
checkDraft(requestDraft($router, 'POST', 10, draft('', 3)), 404, null, 'An archived conversation no longer accepts drafts');
Database::$db->exec('DELETE FROM chat_members WHERE chat_id = 12 AND user_id = 1');
checkDraft(requestDraft($router, 'GET', 12), 404, null, 'A removed member no longer has access');
checkDraft(requestDraft($router, 'POST', 12, draft($text, 1)), 404, null, 'A removed member cannot save a draft');

echo "Composer draft routes enforce account and conversation isolation, CSRF, revision ordering and text limits.\n";
