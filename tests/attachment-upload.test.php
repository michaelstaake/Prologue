<?php

declare(strict_types=1);

use Causette\Installation\InstallDatabase;
use Causette\Storage\AttachmentBudget;

if (getenv('CAUSETTE_RECOVERY_FIXTURE') !== '1' || !is_readable('/run/mysqld/mysqld.sock')) {
    throw new LogicException('Run with the dedicated database socket in an isolated container.');
}

const DB_HOST = 'localhost';
const DB_NAME = 'causette_recovery_fixture';
const DB_USER = 'causette_fixture';
const DB_PASS = 'fixture-only-database-password';

$application = __DIR__ . '/../public_html/app/';
foreach (['core/Database.php', 'core/Model.php', 'models/Setting.php', 'models/Attachment.php',
    'core/Controller.php', 'core/Documents.php', 'controllers/ChatController.php', 'controllers/AttachmentController.php',
    'install/SetupConfiguration.php', 'install/InstallDatabase.php'] as $source) {
    require_once $application . $source;
}

function base_url(string $path): string
{
    return $path;
}

final class Auth
{
    public static int $accountId = 1;

    public static function requireAuth(): object { return self::user(); }
    public static function user(): object { return (object)['id' => self::$accountId, 'role' => 'user']; }
    public static function csrfValidate(): void
    {
        expectUpload(($_POST['csrf_token'] ?? null) === 'fixture-csrf', 'Expected the fixture form token.');
    }
}

final class ErrorHandler
{
    public static function abort(int $status, string $message): never
    {
        http_response_code($status);
        exit;
    }
}

function expectUpload(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

if (PHP_SAPI === 'cli-server') {
    define('STORAGE_FILESYSTEM_ROOT', (string)getenv('CAUSETTE_UPLOAD_FIXTURE_STORAGE'));
    if (isset($_GET['filename'])) {
        (new AttachmentController())->serve(['user_number' => $_GET['owner'], 'filename' => $_GET['filename']]);
    }
    header('Content-Type: application/json');
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            echo '{}';
            return;
        }
        $user = Database::query('SELECT id, user_number FROM users WHERE id = ?', [(int)$_POST['user']])->fetch();
        if (($_POST['action'] ?? '') === 'submit') {
            Attachment::markPendingSubmitted((int)$_POST['chat'], (int)$user->id, 1, [(int)$_POST['attachment_id']]);
            $response = ['status' => Database::query('SELECT status FROM attachments WHERE id = ?',
                [(int)$_POST['attachment_id']])->fetchColumn()];
        } else {
            if (($_POST['action'] ?? '') === 'document') {
                echo json_encode(['error' => \Causette\Storage\Documents::upload((int)$user->id, $_FILES['attachment'], null, false)], JSON_THROW_ON_ERROR);
                return;
            }
            if (($_POST['action'] ?? '') === 'documents') {
                $error = is_callable([\Causette\Storage\Documents::class, 'uploadMultipart'])
                    ? \Causette\Storage\Documents::uploadMultipart((int)$user->id, $_FILES['attachment'], 86400, true)
                    : 'attachment_upload_failed';
                echo json_encode(['error' => $error], JSON_THROW_ON_ERROR);
                return;
            }
            $limited = ($_POST['action'] ?? '') === 'limit-write';
            if ($limited && !posix_setrlimit(POSIX_RLIMIT_FSIZE, 4096, POSIX_RLIMIT_INFINITY)) {
                throw new LogicException('Could not inject a short write.');
            }
            try {
                $threadRoot = (int)($_POST['thread_root_id'] ?? 0);
                $response = Attachment::createPendingFromUpload((int)$_POST['chat'], $user, $_FILES['attachment'],
                    threadRootId: $threadRoot === 0 ? null : $threadRoot);
            } finally {
                if ($limited) {
                    posix_setrlimit(POSIX_RLIMIT_FSIZE, POSIX_RLIMIT_INFINITY, POSIX_RLIMIT_INFINITY);
                }
            }
        }
    } catch (PDOException) {
        $response = ['error' => 'fixture_database_failure'];
    }
    echo json_encode($response, JSON_THROW_ON_ERROR);
    return;
}

function uploadFixture(
    string $address, string|array $bytes, string $filename, int $user = 1, int $chat = 1, string $action = '', int $id = 0,
    int $threadRoot = 0
): array
{
    $boundary = 'fixture-multipart-' . bin2hex(random_bytes(8));
    $body = "--{$boundary}\r\nContent-Disposition: form-data; name=\"user\"\r\n\r\n{$user}\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"chat\"\r\n\r\n{$chat}\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"action\"\r\n\r\n{$action}\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"attachment_id\"\r\n\r\n{$id}\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"thread_root_id\"\r\n\r\n{$threadRoot}\r\n";
    $field = is_array($bytes) ? 'attachment[]' : 'attachment';
    foreach (is_array($bytes) ? $bytes : [$filename => $bytes] as $name => $contents) {
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$field}\"; filename=\"{$name}\"\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n{$contents}\r\n";
    }
    $body .= "--{$boundary}--\r\n";
    $response = file_get_contents("http://{$address}/", false, stream_context_create(['http' => [
        'method' => 'POST', 'header' => "Content-Type: multipart/form-data; boundary={$boundary}",
        'content' => $body, 'timeout' => 5, 'ignore_errors' => true,
    ]]));
    return json_decode($response, true, 8, JSON_THROW_ON_ERROR);
}

function fixturePng(int $width, int $height, bool $varied = false): string
{
    $chunk = static fn(string $type, string $data): string =>
        pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    $pixels = '';
    for ($row = 0; $row < $height; $row++) {
        $pixels .= "\0" . ($varied ? random_bytes(3 * $width) : str_repeat("\0", 3 * $width));
    }
    return "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
        . $chunk('IDAT', gzcompress($pixels))
        . $chunk('IEND', '');
}

$db = Database::getInstance();
expectUpload($db->query('SHOW TABLES')->fetchAll() === [], 'Upload tests require an empty database.');
$storage = sys_get_temp_dir() . '/causette-upload-' . bin2hex(random_bytes(8));
expectUpload(mkdir($storage, 0700), 'Cannot create fixture storage.');
define('STORAGE_FILESYSTEM_ROOT', $storage);
(new InstallDatabase($storage))->install([
    'url' => 'https://uploads.example.test',
    'database' => ['host' => DB_HOST, 'name' => DB_NAME, 'user' => DB_USER, 'password' => DB_PASS],
], 'fixtureadmin', 'admin@example.test', 'fixture-only-upload-password');
$db->exec("INSERT INTO users (id, username, email, password, user_number)
    VALUES (2, 'fixturepeer', 'peer@example.test', 'fixture-disabled-password', '1234123412341234')");
$db->exec("INSERT INTO chats (id, chat_number, type, created_by) VALUES
    (1, '1234123412341111', 'group', 1), (2, '1234123412342222', 'group', 1)");
$db->exec("INSERT INTO messages (id, chat_id, user_id, content) VALUES (1, 1, 1, 'Fixture message')");
Setting::set('attachments_accepted_file_types', 'pdf,png');
putenv('CAUSETTE_UPLOAD_FIXTURE_STORAGE=' . $storage);

$socket = stream_socket_server('tcp://127.0.0.1:0');
expectUpload(is_resource($socket), 'Cannot allocate a loopback fixture port.');
$address = stream_socket_get_name($socket, false);
fclose($socket);
$server = proc_open([
    'sh', '-c', 'trap "" XFSZ; exec "$@"', 'fixture-server',
    PHP_BINARY, '-d', 'pdo_mysql.default_socket=/run/mysqld/mysqld.sock',
    '-d', 'memory_limit=12M', '-d', 'display_errors=0', '-S', $address, __FILE__,
], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', $storage . '/server.log', 'w']], $pipes);
expectUpload(is_resource($server), 'Cannot start the upload fixture server.');

$files = static fn(): array => glob($storage . '/attachments/*/*') ?: [];
$pdf = "%PDF-1.4\n% fixture document\n%%EOF\n";
$cases = [
    'account quota' => ['attachments_user_quota_bytes', '4096', 1, 2],
    'conversation quota' => ['attachments_chat_quota_bytes', '4096', 2, 1],
    'site quota' => ['attachments_site_quota_bytes', '4096', 2, 2],
    'pending quota' => ['attachments_pending_limit', '1', 1, 2],
];
$failures = 0;
$test = static function (string $name, callable $check) use (&$failures, $db, $files): void {
    try {
        $check();
        echo "$name: passed\n";
    } catch (Throwable $failure) {
        $failures++;
        fwrite(STDERR, "$name: " . $failure->getMessage() . "\n");
    } finally {
        $db->exec('DELETE FROM attachments');
        foreach ($files() as $file) {
            unlink($file);
        }
    }
};

try {
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        if (@file_get_contents("http://{$address}/") === '{}') {
            $ready = true;
            break;
        }
        usleep(20000);
    }
    expectUpload($ready, 'Upload fixture did not start.');

    $test('PHP upload refusal with all supported formats enabled', static function () use ($address, $pdf, $db, $files): void {
        Setting::set('attachments_accepted_file_types', implode(',', Attachment::supportedExtensions()));
        Setting::set('documents_enabled', '1');
        Setting::set('documents_verify_content', '0');
        $phpSource = "<?php\n/* Inert source fixture. */\n";
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        expectUpload($finfo->buffer($phpSource) === 'text/x-php', 'The fixture must be recognized as PHP.');
        $failures = [];
        try {
            foreach (['fixture.PHP', 'fixture.php81', 'fixture.PHTML', 'fixture.PHaR', 'fixture.pht.pdf', 'fixture.PHp8.pdf'] as $name) {
                foreach (['', 'document'] as $action) {
                    if ((uploadFixture($address, $pdf, $name, action: $action)['error'] ?? null) !== 'attachment_invalid_type') {
                        $failures[] = $name . ' on ' . ($action ?: 'attachment');
                    }
                }
            }
            if ((uploadFixture($address, $phpSource, 'fixture.pdf', action: 'document')['error'] ?? null) !== 'attachment_invalid_type') {
                $failures[] = 'PHP content in a PDF-named document';
            }
            expectUpload($failures === [], 'Uploads accepted: ' . implode(', ', $failures));
            expectUpload($files() === [] && (int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn() === 0,
                'Rejected uploads must leave no stored file or document.');
            $document = uploadFixture($address, $pdf, 'fixture.pdf', action: 'document');
            expectUpload(array_key_exists('error', $document) && $document['error'] === null
                && (int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn() === 1,
                'A real PDF remains accepted when the optional comparison is off.');
            expectUpload((uploadFixture($address, $pdf, 'fixture.pdf')['success'] ?? false), 'A real attachment remains accepted.');
        } finally {
            Setting::set('attachments_accepted_file_types', 'pdf,png');
            Setting::set('documents_enabled', '0');
            Setting::set('documents_verify_content', '1');
            $db->exec('DELETE FROM documents');
        }
    });

    $test('native document batches share options and publish atomically', static function () use ($address, $db, $pdf, $storage): void {
        Setting::set('documents_enabled', '1');
        $before = glob($storage . '/documents/*') ?: [];
        $valid = ['first.pdf' => $pdf, 'second.pdf' => $pdf . '% another PDF'];
        try {
            $uploaded = uploadFixture($address, $valid, '', action: 'documents');
            expectUpload(array_key_exists('error', $uploaded) && $uploaded['error'] === null,
                'Both native multipart entries must be accepted.');
            $rows = $db->query('SELECT original_name, allow_member_delete, expires_at FROM documents ORDER BY original_name')->fetchAll();
            expectUpload(array_column($rows, 'original_name') === array_keys($valid)
                && (int)$rows[0]->allow_member_delete === 1 && (int)$rows[1]->allow_member_delete === 1
                && $rows[0]->expires_at === $rows[1]->expires_at
                && abs(strtotime($rows[0]->expires_at . ' UTC') - time() - 86400) < 60,
                'Every entry shares one relative expiry and the member-delete setting.');
            $stored = glob($storage . '/documents/*') ?: [];
            $invalid = uploadFixture($address, ['first.pdf' => $pdf, 'invalid.pdf' => 'plain fixture text'], '', action: 'documents');
            expectUpload($invalid['error'] === 'attachment_invalid_type'
                && (int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn() === 2
                && (glob($storage . '/documents/*') ?: []) === $stored,
                'An invalid later upload leaves no newly published files or reservations.');
            $excess = [];
            for ($index = 0; $index <= \Causette\Storage\Documents::uploadFileLimit(); $index++) {
                $excess["file-{$index}.pdf"] = $pdf;
            }
            expectUpload(uploadFixture($address, $excess, '', action: 'documents')['error'] === 'documents_batch_limit',
                'Entries above the batch limit must be refused in the native multipart handler.');
            Setting::set('attachments_user_quota_bytes', '12288');
            $tooManyBytes = uploadFixture($address, $valid, '', action: 'documents');
            expectUpload($tooManyBytes['error'] === 'attachment_quota_exceeded'
                && (int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn() === 2
                && (glob($storage . '/documents/*') ?: []) === $stored,
                'A request exceeding the available quota rolls back previously staged files.');
        } finally {
            Setting::set('documents_enabled', '0');
            Setting::set('attachments_user_quota_bytes', '268435456');
            $db->exec('DELETE FROM documents');
            foreach (array_diff(glob($storage . '/documents/*') ?: [], $before) as $path) {
                unlink($path);
            }
        }
    });

    $test('attachment download stays inside its storage directory', static function () use ($address, $db, $pdf, $storage, $files): void {
        $db->exec('INSERT INTO chat_members (chat_id, user_id) VALUES (1, 1)');
        try {
            $upload = uploadFixture($address, $pdf, 'fixture.pdf');
            expectUpload($upload['success'] ?? false, 'Could not upload the regular fixture file.');
            $file = $files()[0];
            $owner = Database::query('SELECT user_number FROM users WHERE id = 1')->fetchColumn();
            $url = "http://{$address}/?owner={$owner}&filename=" . basename($file);
            expectUpload(file_get_contents($url) === $pdf, 'The authorized member can read a regular attachment.');
            $authorizedHeaders = $http_response_header ?? [];
            $other = $storage . '/other-fixture.txt';
            file_put_contents($other, 'private fixture outside attachments');
            unlink($file);
            expectUpload(symlink($other, $file), 'Could not create the synthetic storage fixture.');
            $body = file_get_contents($url, false, stream_context_create(['http' => ['ignore_errors' => true]]));
            expectUpload(str_contains($http_response_header[0] ?? '', ' 404 ') && $body === '',
                'A linked storage entry must return 404 without sending bytes.');
            expectUpload(in_array('Cross-Origin-Resource-Policy: same-origin', $authorizedHeaders, true),
                'Other origins may not embed an authenticated attachment response.');
        } finally {
            $db->exec('DELETE FROM chat_members WHERE chat_id = 1 AND user_id = 1');
        }
    });

    $test('message attachment list limit', static function (): void {
        $controller = new ChatController();
        $parse = new ReflectionMethod(ChatController::class, 'parseAttachmentIds');
        expectUpload($parse->invoke($controller, '12,13') === [12, 13], 'An ordinary selection must remain usable.');
        expectUpload($parse->invoke($controller, implode(',', range(1, 101))) === null,
            'Too many attachment IDs must be refused before taking the storage lock.');
        expectUpload($parse->invoke($controller, str_repeat('1,', 1500)) === null,
            'The parameter text must have a size limit even when IDs repeat.');
    });

    $test('upload file names', static function () use ($address, $pdf): void {
        $upload = uploadFixture($address, $pdf, 'Compte.rendu+été!.pdf');
        expectUpload(($upload['success'] ?? false) && $upload['attachment']['original_name'] === 'Compte_rendu_été_.pdf',
            'Replace problematic characters in the stem while preserving readable Unicode and the final extension.');
        $long = uploadFixture($address, $pdf, str_repeat('é', 130) . '.pdf');
        expectUpload(($long['success'] ?? false) && $long['attachment']['original_name'] === str_repeat('é', 125) . '.pdf',
            'Trim an oversized filename without splitting a UTF-8 character or losing the extension.');
        $unsupported = uploadFixture($address, $pdf, 'Compte.rendu.pdf.txt');
        expectUpload(($unsupported['error'] ?? null) === 'attachment_invalid_type',
            'The final extension must still be allowed.');
        $extensionless = uploadFixture($address, $pdf, 'Compte rendu');
        expectUpload(($extensionless['error'] ?? null) === 'attachment_invalid_type',
            'Uploads without an extension use the file type error.');
        $mismatch = uploadFixture($address, $pdf, 'Compte.rendu.png');
        expectUpload(($mismatch['error'] ?? null) === 'attachment_invalid_type',
            'Normalizing the name does not override the detected file type.');
    });

    $test('WebM and Matroska uploads', static function () use ($address): void {
        // EBML headers from synthetic VP9 videos identify the container to Fileinfo.
        $webm = hex2bin('1a45dfa39f4286810142f7810142f2810442f381084282847765626d4287810242858102');
        $mkv = hex2bin('1a45dfa3a34286810142f7810142f2810442f381084282886d6174726f736b61428781044285810218538067');
        Setting::set('attachments_accepted_file_types', 'webm,mkv');
        try {
            foreach ([['webm', $webm, $mkv], ['mkv', $mkv, $webm]] as [$extension, $matching, $mismatch]) {
                $name = 'fixture.' . $extension;
                $accepted = uploadFixture($address, $matching, $name);
                expectUpload(($accepted['success'] ?? false) && $accepted['attachment']['file_extension'] === $extension,
                    'An enabled video format must be accepted when Fileinfo identifies its container.');
                expectUpload((uploadFixture($address, $mismatch, $name)['error'] ?? null) === 'attachment_invalid_type',
                    'Changing a container extension must not bypass the upload check.');
            }
        } finally {
            Setting::set('attachments_accepted_file_types', 'pdf,png');
        }
    });

    foreach ($cases as $name => [$key, $value, $user, $chat]) {
        $test($name, static function () use ($address, $pdf, $files, $db, $key, $value, $user, $chat): void {
            Setting::set($key, $value);
            try {
                expectUpload((uploadFixture($address, $pdf, 'first.pdf')['success'] ?? false) === true,
                    'An authorized upload must fit at the quota boundary.');
                $second = uploadFixture($address, $pdf . "% next file\n", 'second.pdf', $user, $chat);
                expectUpload(($second['error'] ?? null) === 'attachment_quota_exceeded',
                    'The next upload must be refused by the configured quota.');
                expectUpload(count($files()) === 1 && (int)$db->query('SELECT COUNT(*) FROM attachments')->fetchColumn() === 1,
                    'A refused upload must leave existing bytes and rows unchanged.');
            } finally {
                Database::query('DELETE FROM settings WHERE `key` = ?', [$key]);
            }
        });
    }

    $test('image decode headroom', static function () use ($address, $files): void {
        $result = uploadFixture($address, fixturePng(800, 600), 'normal.png');
        expectUpload(($result['error'] ?? null) === 'attachment_image_too_large' && $files() === [],
            'A normal image must be refused before decoding when the process has insufficient headroom.');
        if (extension_loaded('gd')) {
            $small = uploadFixture($address, fixturePng(16, 16), 'small.png');
            expectUpload(($small['success'] ?? false) && $small['attachment']['width'] === 16 && count($files()) === 1,
                'A small PNG must still be re-encoded and stored.');
        } else {
            echo "small PNG re-encode: skipped (GD unavailable)\n";
        }
    });

    $test('image pixel ceiling', static function (): void {
        $previousLimit = ini_set('memory_limit', '-1');
        try {
            expectUpload(AttachmentBudget::allowsImage(4000, 2000, 500000), 'An image at the pixel ceiling must fit.');
            expectUpload(!AttachmentBudget::allowsImage(4000, 2001, 500000), 'A larger image must exceed the hard pixel ceiling.');
        } finally {
            ini_set('memory_limit', $previousLimit);
        }
    });

    $test('concurrent reservation', static function () use ($db, $address, $pdf, $files): void {
        $name = AttachmentBudget::lockName();
        expectUpload((string)Database::query('SELECT GET_LOCK(?, 0)', [$name])->fetchColumn() === '1',
            'The independent connection must reserve the attachment budget.');
        try {
            $busy = uploadFixture($address, $pdf, 'reserved.pdf');
            expectUpload(($busy['error'] ?? null) === 'attachment_upload_busy'
                && $files() === [] && (int)$db->query('SELECT COUNT(*) FROM attachments')->fetchColumn() === 0,
                'The competing upload must leave storage untouched while a reservation is held.');
        } finally {
            Database::query('SELECT RELEASE_LOCK(?)', [$name]);
        }
        expectUpload((uploadFixture($address, $pdf, 'reserved.pdf')['success'] ?? false) === true,
            'The authorized upload must succeed after the reservation is released.');
    });

    $test('submission while deletion owns the lock', static function () use ($address, $pdf): void {
        $upload = uploadFixture($address, $pdf, 'pending.pdf');
        expectUpload($upload['success'] ?? false, 'The fixture upload must succeed.');
        $id = $upload['attachment']['id'];
        $name = AttachmentBudget::lockName();
        expectUpload((string)Database::query('SELECT GET_LOCK(?, 0)', [$name])->fetchColumn() === '1',
            'The independent connection must hold the deletion lock.');
        try {
            expectUpload(uploadFixture($address, $pdf, 'unused.pdf', 1, 1, 'submit', $id)['status'] === 'pending',
                'Submitting must not change a pending attachment while deletion holds the storage lock.');
        } finally {
            Database::query('SELECT RELEASE_LOCK(?)', [$name]);
        }
        expectUpload(uploadFixture($address, $pdf, 'unused.pdf', 1, 1, 'submit', $id)['status'] === 'submitted',
            'The authorized submission must succeed when the lock is available.');
    });

    $test('thread reply media scope, retry and deletion', static function () use ($address, $pdf, $application, $db, $files): void {
        foreach (['models/Chat.php', 'models/Message.php', 'models/User.php'] as $source) {
            require_once $application . $source;
        }
        $db->exec("INSERT INTO messages (id, chat_id, user_id, content) VALUES (2, 1, 1, 'Another root')");
        $db->exec('INSERT INTO chat_members (chat_id, user_id) VALUES (1, 1), (1, 2)');
        Setting::set('group_delete_window_1', 'forever');
        $thread = uploadFixture($address, $pdf, 'thread.pdf', threadRoot: 1)['attachment'];
        $ordinary = uploadFixture($address, $pdf . '% another PDF', 'message.pdf')['attachment'];
        $threadId = $thread['id'];
        $ordinaryId = $ordinary['id'];
        expectUpload(array_map('intval', array_column(Attachment::listPendingForChatUser(1, 1), 'id')) === [$ordinaryId]
            && array_map('intval', array_column(Attachment::listPendingForChatUser(1, 1, 1), 'id')) === [$threadId],
            'Pending attachments must appear only in the composer that owns them.');
        expectUpload(!Attachment::markPendingSubmitted(1, 1, 2, [$threadId]),
            'The ordinary message composer cannot consume a thread upload.');
        $response = new class extends ChatController {
            public array $response = [];
            protected function json($data, $status = 200) { $this->response = [$status, $data]; }
        };
        $requestId = 'c8cc6f7a-fdc7-4ea6-81ef-' . bin2hex(random_bytes(6));
        $_POST = ['attachment_ids' => (string)$threadId, 'content' => '', 'csrf_token' => 'fixture-csrf',
            'client_key' => $requestId];
        $response->replyToThread(['message_id' => '2']);
        expectUpload($response->response[0] === 409
            && (int)$db->query('SELECT COUNT(*) FROM thread_replies')->fetchColumn() === 0,
            'A reply on another root must reject the pending file without storing partial text.');
        Auth::$accountId = 2;
        $response->replyToThread(['message_id' => '1']);
        expectUpload($response->response[0] === 409, 'Another member cannot claim the pending file.');
        Auth::$accountId = 1;
        $response->replyToThread(['message_id' => '1']);
        [$status, $result] = $response->response;
        $reply = $result['reply'] ?? [];
        expectUpload($status === 200 && $reply['content'] === '' && array_column($reply['attachments'], 'id') === [$threadId],
            'A member can send an attachment-only reply with its authorized file.');
        $response->replyToThread(['message_id' => '1']);
        expectUpload($response->response === [$status, $result], 'Retrying the attachment reply preserves its identity.');
        $_POST['attachment_ids'] = (string)$ordinaryId;
        $response->replyToThread(['message_id' => '1']);
        expectUpload($response->response[0] === 409, 'A retry cannot replace the original reply attachment list.');
        $roots = [(object)['id' => 1]];
        Attachment::attachSubmittedToMessages($roots);
        expectUpload($roots[0]->attachments === [], 'Thread attachments do not appear in the root message timeline.');

        $ids = ['message_id' => '1', 'reply_id' => (string)$reply['id']];
        $_POST = ['reaction_code' => '1F44D', 'csrf_token' => 'fixture-csrf'];
        $response->setThreadReplyReaction($ids);
        $response->setThreadReplyReaction($ids);
        expectUpload($response->response === [200, ['reactions' => [
            ['reaction_code' => '1F44D', 'count' => 1, 'reacted_by_current_user' => true],
        ]]], 'Repeated reaction writes retain one selection per member.');
        Auth::$accountId = 2;
        $response->setThreadReplyReaction(['message_id' => '2'] + $ids);
        expectUpload($response->response[0] === 404, 'Reactions must target a reply of the authorized root.');
        $db->exec('DELETE FROM chat_members WHERE chat_id = 1 AND user_id = 2');
        $response->setThreadReplyReaction($ids);
        expectUpload($response->response[0] === 404, 'A removed member cannot react to the reply.');
        Auth::$accountId = 1;
        $_POST['reaction_code'] = '';
        $response->setThreadReplyReaction($ids);
        expectUpload($response->response === [200, ['reactions' => []]], 'A reaction can be removed.');
        $response->deleteThreadReply($ids);
        expectUpload($response->response[0] === 200 && count($files()) === 1,
            'Deleting the reply must release its attachment bytes and retain the other composer file.');
    });

    $test('deduplicated quota and owner deletion', static function () use ($address, $pdf, $files, $db): void {
        Setting::set('attachments_site_quota_bytes', '8192');
        try {
            $first = uploadFixture($address, $pdf, 'owner.pdf', 1, 1);
            $copy = uploadFixture($address, $pdf, 'copy.pdf', 2, 2);
            expectUpload(($first['success'] ?? false) && ($copy['success'] ?? false) && count($files()) === 1,
                'Both authorized attachments must share one physical copy.');
            expectUpload(($db->query('SELECT dedup_source_id FROM attachments WHERE user_id = 2')->fetchColumn())
                == $first['attachment']['id'], 'The accepted copy must point to the original file owner.');
            $full = uploadFixture($address, $pdf, 'extra.pdf', 1, 2);
            expectUpload(($full['error'] ?? null) === 'attachment_quota_exceeded', 'A reference must spend logical quota.');
            expectUpload(Attachment::deletePendingByIdForUser($first['attachment']['id'], 1),
                'Deletion must leave the other reference available.');
            expectUpload(count($files()) === 1 && file_get_contents($files()[0]) === $pdf,
                'Deleting the original must retain exactly the shared bytes.');
            expectUpload((uploadFixture($address, $pdf . "% another document\n", 'remaining.pdf')['success'] ?? false) === true,
                'Deleting an attachment must free its quota.');
        } finally {
            Database::query('DELETE FROM settings WHERE `key` = ?', ['attachments_site_quota_bytes']);
        }
    });

    $test('file cleanup on database error', static function () use ($address, $files, $pdf, $db): void {
        $db->exec("CREATE TRIGGER fixture_refuse_attachment BEFORE INSERT ON attachments FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture attachment insert refused'");
        try {
            $failed = uploadFixture($address, $pdf, 'retry.pdf');
            expectUpload(in_array($failed['error'] ?? null, ['fixture_database_failure', 'attachment_upload_failed'], true),
                'The injected database failure must be reported as a failed upload.');
            expectUpload($files() === [], 'A failed insert must leave no file behind.');
        } finally {
            $db->exec('DROP TRIGGER fixture_refuse_attachment');
        }
        expectUpload((uploadFixture($address, $pdf, 'retry.pdf')['success'] ?? false) && count($files()) === 1,
            'An authorized retry must store exactly one file.');
        $db->exec("CREATE TRIGGER fixture_refuse_attachment BEFORE INSERT ON attachments FOR EACH ROW
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture duplicate insert refused'");
        try {
            $refusedCopy = uploadFixture($address, $pdf, 'same.pdf', 2, 2);
            expectUpload(($refusedCopy['error'] ?? null) === 'attachment_upload_failed'
                && count($files()) === 1 && file_get_contents($files()[0]) === $pdf
                && (int)$db->query('SELECT COUNT(*) FROM attachments')->fetchColumn() === 1,
                'A rejected deduplicated upload must preserve the existing bytes and row.');
        } finally {
            $db->exec('DROP TRIGGER fixture_refuse_attachment');
        }
    });

    if (extension_loaded('gd') && function_exists('posix_setrlimit')) {
        $test('short image write', static function () use ($address, $files, $db): void {
            $png = fixturePng(128, 128, true);
            expectUpload(strlen($png) > 4096, 'The fixture must be larger than the injected file limit.');
            $failed = uploadFixture($address, $png, 'short.png', 1, 1, 'limit-write');
            expectUpload(($failed['error'] ?? null) === 'attachment_upload_failed' && $files() === []
                && (int)$db->query('SELECT COUNT(*) FROM attachments')->fetchColumn() === 0,
                'A short write must retain neither a file nor a row.');
        });
    } else {
        echo "short image write: skipped (requires GD and POSIX limits)\n";
    }
} finally {
    proc_terminate($server);
    proc_close($server);
}
exit($failures === 0 ? 0 : 1);
