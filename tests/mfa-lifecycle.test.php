<?php

declare(strict_types=1);

use Causette\Installation\InstallDatabase;
use Causette\Localization\DisplayPreferences;
use Causette\Security\AccountPassword;
use Causette\Security\AuthChallenge;

if (getenv('CAUSETTE_RECOVERY_FIXTURE') !== '1' || !is_readable('/run/mysqld/mysqld.sock')) {
    throw new LogicException('Run with the dedicated fixture database');
}

const DB_HOST = 'localhost';
const DB_NAME = 'causette_recovery_fixture';
const DB_USER = 'causette_fixture';
const DB_PASS = 'fixture-only-database-password';
const FIXTURE_PASSWORD = 'fixture-only-mfa-password';
const CSRF_SECRET = 'fixture-only-secret-for-testing-mfa';

$application = __DIR__ . '/../public_html/app/';
spl_autoload_register(static function (string $class) use ($application): void {
    foreach (['core', 'models', 'controllers'] as $directory) {
        $file = $application . $directory . '/' . $class . '.php';
        if (is_file($file)) {
            require_once $file;
            return;
        }
    }
});
require $application . 'install/SetupConfiguration.php';
require $application . 'install/InstallDatabase.php';
require $application . 'modules/2fa/TwoFAManager.php';
require $application . 'modules/2fa/totp/TOTPTwoFAProvider.php';
require $application . 'modules/2fa/email/EmailTwoFAProvider.php';

function expectMfa(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

final class MfaFixtureRedirect extends RuntimeException {}

final class MfaFixtureController extends AuthController
{
    public array $messages = [];
    public array $outgoingMail = [];
    public array $viewData = [];

    protected function view($view, $data = [])
    {
        expectMfa($view === 'auth/register', 'Expected the registration view');
        $this->viewData = $data;
    }

    protected function redirect($url): never
    {
        throw new MfaFixtureRedirect($url);
    }

    protected function sendEmail($to, $subject, $body): bool
    {
        $this->outgoingMail[] = [$to, $subject, $body];
        preg_match('/<b>([0-9]{6})<\/b>/', $body, $matches);
        $this->messages[] = $matches[1] ?? '';
        return true;
    }
}

final class MfaFixtureMailFactor extends EmailTwoFAProvider
{
    public ?string $deliveredCode = null;
    public ?string $subject = null;
    public ?string $body = null;

    public function isAvailable(int $userId): bool
    {
        return true;
    }

    protected function sendEmail(string $to, string $subject, string $body): bool
    {
        expectMfa($to === 'peer@example.test', 'The email factor must send only to the synthetic account');
        preg_match('/<b>([0-9]{6})<\/b>/', $body, $matches);
        $this->deliveredCode = $matches[1] ?? null;
        $this->subject = $subject;
        $this->body = $body;
        return $this->deliveredCode !== null;
    }
}

final class MfaFixtureSettings extends HomeController
{
    public ?string $deliveredCode = null;
    public ?string $subject = null;
    public ?string $body = null;

    protected function redirect($url): never
    {
        throw new MfaFixtureRedirect($url);
    }

    protected function sendEmail($to, $subject, $body): bool
    {
        expectMfa($to === 'changed@example.test', 'The confirmation must go to the requested new address');
        preg_match('/<b>([0-9]{6})<\/b>/', $body, $matches);
        $this->deliveredCode = $matches[1] ?? null;
        $this->subject = $subject;
        $this->body = $body;
        return $this->deliveredCode !== null;
    }
}

final class InvitationMailFixture extends HomeController
{
    public array $attempts = [];

    protected function redirect($url): never
    {
        throw new MfaFixtureRedirect($url);
    }

    protected function sendEmail($to, $subject, $body): bool
    {
        expectMfa(!Database::getInstance()->inTransaction(), 'Email delivery must run outside the invitation transaction');
        $this->attempts[$to] = [$subject, $body];
        return $to !== 'refused@example.test';
    }
}

function is_https_request(): bool
{
    return true;
}

function base_url($path = ''): string
{
    require_once __DIR__ . '/../public_html/app/core/RequestOrigin.php';
    return (new \Causette\Security\RequestOrigin('https://mfa.example.test/community'))->urlFor($path);
}

function base_path(string $path = ''): string
{
    return '/community/' . ltrim($path, '/');
}

function flash_get(string $key): ?string
{
    $value = $_SESSION['_flash'][$key] ?? null;
    unset($_SESSION['_flash'][$key]);
    return $value;
}

function mfaFixtureAction(callable $action): string
{
    try {
        $action();
    } catch (MfaFixtureRedirect $redirect) {
        return $redirect->getMessage();
    }
    throw new LogicException('Expected a redirect');
}

$mode = $argv[1] ?? '';
if ($mode === 'recovery-worker') {
    echo "ready\n";
    fflush(STDOUT);
    $code = trim((string)fgets(STDIN));
    echo (new TOTPTwoFAProvider())->verifyCode(2, $code, []) ? "accepted\n" : "refused\n";
    exit;
}
if ($mode === 'invitation-worker') {
    $_SERVER['REMOTE_ADDR'] = '198.51.100.29';
    $_SESSION = ['csrf_token' => 'fixture-csrf'];
    $_COOKIE = [];
    $_POST = ['csrf_token' => 'fixture-csrf', 'invite_code' => '2000-3000',
        'username' => 'lockcontender', 'email' => 'contender@example.test', 'password' => FIXTURE_PASSWORD];
    echo "ready\n";
    fflush(STDOUT);
    $location = mfaFixtureAction((new MfaFixtureController())->register(...));
    echo $location === '/register' && ($_SESSION['_flash']['error'] ?? null) === 'invalid_invite'
        ? "unavailable\n" : "unexpected result\n";
    exit;
}

$pdo = Database::getInstance();
expectMfa($pdo->query('SHOW TABLES')->fetchAll() === [], 'MFA fixture requires an empty database');
$storage = sys_get_temp_dir() . '/mfa-' . bin2hex(random_bytes(8));
expectMfa(mkdir($storage, 0700), 'Could not prepare fixture storage');
(new InstallDatabase($storage))->install([
    'url' => 'https://mfa.example.test',
    'database' => ['host' => DB_HOST, 'name' => DB_NAME, 'user' => DB_USER, 'password' => DB_PASS],
], 'fixtureadmin', 'admin@example.test', FIXTURE_PASSWORD);
Database::query("INSERT INTO users (id, username, email, password, user_number, email_verified_at)
    VALUES (2, 'fixturepeer', 'peer@example.test', ?, '1111222233334444', NOW())", [password_hash(FIXTURE_PASSWORD, PASSWORD_DEFAULT)]);

if ($mode === 'trust') {
    Setting::set('twofa_frequency_2', 'trusted');
    Database::query("INSERT INTO user_trusted_ips (user_id, ip) VALUES (2, '192.0.2.12')");
    expectMfa(Auth::needs2FA(2, '192.0.2.12'), 'Legacy IP trust must leave a different browser subject to MFA');
    $token = bin2hex(random_bytes(32));
    $stored = hash('sha256', $token);
    Setting::set('auth_mfa_devices_2', json_encode([$stored => time() + 3600]));
    expectMfa(!Auth::needs2FA(2, $token), 'A valid browser credential must be recognized');
    expectMfa(Auth::needs2FA(2, $stored) && Auth::needs2FA(1, $token), 'A digest or another account must not be accepted');
    Setting::set('auth_mfa_devices_2', json_encode([$stored => time() - 1]));
    expectMfa(Auth::needs2FA(2, $token), 'An expired browser credential must be rejected by the server');
    Setting::set('twofa_frequency_1', 'trusted');
    Setting::set('auth_mfa_devices_1', json_encode([$stored => time() + 3600]));
    expectMfa(Auth::needs2FA(1, $token), 'An administrator must still use the second factor');
    echo "Same-address clients, token scoping, server expiry and administrator policy passed\n";
    exit;
}

if ($mode === 'maintenance') {
    define('CAUSETTE_DATABASE_VERSION', '1.0.7');
    define('CAUSETTE_UPDATE_SOURCES', ['1.0.6']);
    session_start();
    $controller = new MfaFixtureController();
    $mail = new MfaFixtureMailFactor();
    (new ReflectionProperty(TwoFAManager::class, 'providers'))->setValue(null, [$mail]);
    foreach ([
        ['admin', '1.0.6', '/update', 'An administrator must reach the pending update immediately after email MFA'],
        ['user', '1.0.6', '/', 'A regular account must remain behind the maintenance gate'],
        ['admin', '1.0.7', '/', 'An administrator on the current schema must reach the dashboard'],
    ] as $index => [$role, $version, $destination, $description]) {
        Database::query('UPDATE users SET role = ? WHERE id = 2', [$role]);
        Setting::set('database_version', $version);
        $_SERVER['REMOTE_ADDR'] = '198.51.100.' . (10 + $index);
        $_SESSION = ['csrf_token' => 'fixture-csrf'];
        $_COOKIE = [];
        $_POST = ['csrf_token' => 'fixture-csrf', 'identifier' => 'fixturepeer', 'password' => FIXTURE_PASSWORD];
        expectMfa(mfaFixtureAction($controller->login(...)) === '/2fa'
            && !isset($_SESSION['user_id']) && $mail->deliveredCode !== null, 'Password validation must leave the second factor pending');
        $_POST = ['csrf_token' => 'fixture-csrf', 'code' => $mail->deliveredCode];
        expectMfa(mfaFixtureAction($controller->verify2FA(...)) === $destination && (int)Auth::user()?->id === 2, $description);
    }
    session_write_close();
    echo "Pending update destinations verified after email MFA.\n";
    exit;
}

if ($mode === 'email') {
    session_start();
    DisplayPreferences::save(['language' => 'fr', 'date_format' => '', 'time_format' => ''], 2);
    Database::query('UPDATE users SET email_verified_at = NULL WHERE id = 2');
    $controller = new MfaFixtureController();
    $mail = new MfaFixtureMailFactor();
    (new ReflectionProperty(TwoFAManager::class, 'providers'))->setValue(null, [$mail]);
    $_SERVER['REMOTE_ADDR'] = '192.0.2.12';
    $_SESSION = ['csrf_token' => 'fixture-csrf'];
    $_COOKIE = [];
    $_POST = ['csrf_token' => 'fixture-csrf', 'identifier' => 'fixturepeer', 'password' => FIXTURE_PASSWORD];
    expectMfa(mfaFixtureAction($controller->login(...)) === '/verify-email' && count($controller->messages) === 1,
        'An unverified user must receive an address verification code');
    [$to, $subject, $body] = $controller->outgoingMail[0];
    expectMfa($to === 'peer@example.test' && $subject === 'Confirmez votre adresse Causette'
        && str_contains($body, 'Votre code de vérification est <b>') && str_contains($body, 'valable 10 minutes'),
        'The verification email must use the account language and include its validity period');
    expectMfa(str_ends_with((string)Setting::get('auth_limit_login_2'), ':1'),
        'A password check must spend the account login budget before email verification');
    $staleSession = $_SESSION;
    $_POST = ['csrf_token' => 'fixture-csrf'];
    for ($send = 0; $send < 3; $send++) {
        expectMfa(mfaFixtureAction($controller->resendVerifyEmail(...)) === '/verify-email', 'A resend must return to email verification');
    }
    expectMfa(count($controller->messages) === 3 && ($_SESSION['_flash']['error'] ?? '') === 'too_many_attempts',
        'Initial delivery and resends must share the account issuance limit');
    $recentSession = $_SESSION;
    $_SESSION = $staleSession;
    $_POST['code'] = $controller->messages[0];
    expectMfa(mfaFixtureAction($controller->verifyEmail(...)) === '/verify-email' && User::find(2)->email_verified_at === null,
        'The previous browser request must not verify the address with a superseded code');
    $_SESSION = $recentSession;
    $_POST['code'] = $controller->messages[2];
    expectMfa(mfaFixtureAction($controller->verifyEmail(...)) === '/login' && !isset($_SESSION['user_id'])
        && User::find(2)->email_verified_at !== null, 'Email confirmation must not bypass the configured second factor');
    $_POST = ['csrf_token' => 'fixture-csrf', 'identifier' => 'fixturepeer', 'password' => FIXTURE_PASSWORD];
    expectMfa(mfaFixtureAction($controller->login(...)) === '/2fa' && is_string($mail->deliveredCode),
        'Verified address must proceed through the email second factor');
    expectMfa($mail->subject === 'Votre code de connexion Causette'
        && str_contains($mail->body ?? '', 'Votre code de connexion est <b>')
        && str_contains($mail->body ?? '', 'valable 10 minutes'),
        'The email factor must send the localized content and validity period');
    expectMfa(str_ends_with((string)Setting::get('auth_limit_login_2'), ':2'),
        'A valid password must spend the same account budget and leave previous attempts counted');
    $challenge = json_decode(Setting::get('auth_challenge_mfa_2'), true);
    expectMfa(is_string($challenge['proof']) && strlen($challenge['proof']) === 64
        && $challenge['proof'] !== $mail->deliveredCode, 'The durable state must hold a keyed proof of the delivered code');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.90';
    $_POST = ['csrf_token' => 'fixture-csrf', 'code' => $mail->deliveredCode];
    expectMfa(mfaFixtureAction($controller->verify2FA(...)) === '/' && (int)Auth::user()?->id === 2,
        'An authorized browser must be able to finish email MFA after its network changes');
    expectMfa(Setting::get('auth_challenge_mfa_2') === null, 'Completing the email factor must consume the challenge');

    Setting::set('auth_limit_login_2', intdiv(time(), 600) . ':8');
    $_SESSION = ['csrf_token' => 'fixture-csrf'];
    $_COOKIE = [];
    $_SERVER['REMOTE_ADDR'] = '198.51.100.27';
    $_POST = ['csrf_token' => 'fixture-csrf', 'identifier' => 'peer@example.test', 'password' => FIXTURE_PASSWORD];
    expectMfa(mfaFixtureAction($controller->login(...)) === '/login' && !isset($_SESSION['2fa_pending_user'])
        && Setting::get('auth_challenge_mfa_2') === null,
        'An exhausted login budget must follow the account across its identifier and network');
    session_write_close();
    echo "Email verification, bounded resends, proof storage and email MFA passed with a synthetic transport\n";
    exit;
}

if ($mode === 'registration-mail') {
    session_start();
    $_SERVER['REMOTE_ADDR'] = '192.0.2.12';
    $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'en-US';
    $_COOKIE = [];
    Database::query("UPDATE users SET role = 'admin' WHERE id = 2");
    Database::query("INSERT INTO invite_codes (code, creator_id) VALUES ('1000-2000', 1)");
    Setting::set('new_user_notification', '1');
    DisplayPreferences::save(['language' => 'fr', 'date_format' => 'locale', 'time_format' => '24h']);
    DisplayPreferences::save(['language' => 'en', 'date_format' => '', 'time_format' => ''], 1);
    $controller = new MfaFixtureController();
    foreach ([['1000-2000', 'invitedpeer', 'invited&team@example.test'], ['', 'publicpeer', 'public@example.test']]
        as [$invite, $username, $email]) {
        Setting::set('invite_code_required', $invite !== '' ? '1' : '0');
        $_SESSION = ['csrf_token' => 'fixture-csrf'];
        $_POST = ['csrf_token' => 'fixture-csrf', 'invite_code' => $invite,
            'username' => $username, 'email' => $email, 'password' => FIXTURE_PASSWORD];
        $controller->outgoingMail = [];
        expectMfa(mfaFixtureAction($controller->register(...)) === '/verify-email', 'Registration must reach email verification');
        $byRecipient = array_column($controller->outgoingMail, null, 0);
        expectMfa(count($controller->outgoingMail) === 3
            && isset($byRecipient['admin@example.test'], $byRecipient['peer@example.test'], $byRecipient[$email]),
            'Both administrators and the registrant must each receive one email');
        [, $englishSubject, $englishBody] = $byRecipient['admin@example.test'];
        [, $frenchSubject, $frenchBody] = $byRecipient['peer@example.test'];
        expectMfa($englishSubject === 'New user registered' && $frenchSubject === 'Nouvelle inscription sur Causette',
            'Each administrator must receive the subject in their own language');
        expectMfa(str_contains($englishBody, '<b>Username:</b> ' . $username)
            && str_contains($frenchBody, '<b>Nom d’utilisateur :</b> ' . $username)
            && str_contains($frenchBody, '<b>Courriel :</b> ' . htmlspecialchars($email, ENT_QUOTES, 'UTF-8'))
            && str_contains($frenchBody, '<b>Adresse IP :</b> 192.0.2.12'),
            'The translated alert must include the correct registration details');
        $referrer = $invite !== '' ? 'fixtureadmin' : 'Aucun';
        expectMfa(str_contains($frenchBody, '<b>Parrain :</b> ' . $referrer)
            && str_contains($englishBody, '<b>Referred by:</b> ' . ($invite !== '' ? $referrer : 'None')),
            'The alert must identify the referrer or use the localized empty label');
    }
    session_write_close();
    echo "Registration alerts passed in French and English with and without a referral.\n";
    exit;
}

if ($mode === 'invitation-mail') {
    session_start();
    $_SERVER['REMOTE_ADDR'] = '192.0.2.12';
    $_SERVER['HTTP_HOST'] = 'unrelated.example.test';
    $_SERVER['HTTP_X_FORWARDED_HOST'] = 'other.example.test';
    $_SESSION = ['csrf_token' => 'fixture-csrf'];
    Setting::set('invite_code_required', '0');
    $registration = new MfaFixtureController();
    $prefill = '00112233445566778899';
    $_GET = ['invite_code' => $prefill];
    $registration->showRegister();
    extract($registration->viewData);
    ob_start();
    require $application . 'views/auth/register.php';
    $registrationForm = ob_get_clean();
    expectMfa(preg_match('/name="invite_code"[^>]+value="' . $prefill . '"/', $registrationForm) === 1,
        'An emailed invitation link must fill the rendered registration field even when invitations are optional');
    $_GET = ['invite_code' => ['00112233445566778899']];
    $registration->showRegister();
    expectMfa(($registration->viewData['inviteCode'] ?? '') === '', 'Ill-formed links must not prefill a code');

    $sender = new InvitationMailFixture();
    expectMfa(method_exists($sender, 'sendInvites'), 'Settings must provide the invitation mail action');
    Setting::set('invites_enabled', '1');
    Setting::set('invite_codes_per_user', '3');
    Setting::set('mail_transport', 'php');
    $_SESSION = [
        'csrf_token' => 'fixture-csrf',
        'user_id' => 2,
        'auth_session_token' => Auth::registerLoginSession(2, '192.0.2.12', 'fixture browser'),
    ];
    $post = ['csrf_token' => 'fixture-csrf'];
    $send = static function (string $addresses) use ($sender, $post): void {
        $_SESSION['_flash'] = [];
        $_POST = $post + ['invite_emails' => $addresses];
        expectMfa(mfaFixtureAction($sender->sendInvites(...)) === '/settings', 'Sending must redirect back to Settings');
    };
    $count = static fn(): int => (int)Database::query('SELECT COUNT(*) FROM invite_codes WHERE creator_id = 2')->fetchColumn();
    $_POST = $post;
    expectMfa(mfaFixtureAction($sender->generateInvite(...)) === '/settings' && $count() === 1,
        'Manual invite codes must continue to consume the shared quota');
    $send('good@example.test, invalid-without-domain');
    expectMfa($sender->attempts === [] && $count() === 1, 'Invalid addresses must prevent any delivery or code allocation');
    $send('alpha@example.123');
    expectMfa($sender->attempts === [] && $count() === 1 && flash_get('error') === 'invite_email_invalid',
        'An invalid domain suffix must be refused before delivery');
    $send('one@example.test, two@example.test, three@example.test');
    expectMfa($sender->attempts === [] && $count() === 1 && flash_get('error') === 'invite_limit',
        'An over-quota batch must not partially allocate codes or send mail');
    Setting::set('invites_enabled', '0');
    $send('good@example.test');
    expectMfa($sender->attempts === [] && $count() === 1 && flash_get('error') === 'invite_disabled',
        'Disabling invitations must also disable delivery');
    Setting::set('invites_enabled', '1');
    Setting::set('mail_transport', 'smtp');
    $send('good@example.test');
    expectMfa($sender->attempts === [] && $count() === 1 && flash_get('error') === 'invite_email_unconfigured',
        'Unavailable mail transport must not allocate a code');
    Setting::set('mail_transport', 'php');
    $send('first@example.test, FIRST@example.test, refused@example.test');
    expectMfa(array_keys($sender->attempts) === ['first@example.test', 'refused@example.test'] && $count() === 2,
        'A duplicate address must be sent only once, and a failed delivery must release its code and quota');
    expectMfa(flash_get('invite_emails') === 'refused@example.test', 'Only failed addresses may be retained for retry');
    $codeFromBody = static function (string $body): string {
        expectMfa(preg_match('~href="https://mfa\.example\.test/community/register\?invite_code=([a-f0-9]{20})"~', $body, $parts) === 1,
            'Each email must contain a high-entropy code on the configured HTTPS registration URL');
        return $parts[1];
    };
    $sentCode = $codeFromBody($sender->attempts['first@example.test'][1]);
    $failedCode = $codeFromBody($sender->attempts['refused@example.test'][1]);
    expectMfa($sentCode !== $failedCode && str_contains($sender->attempts['first@example.test'][0], 'Causette'),
        'Each recipient must get a distinct Causette-branded invitation');
    expectMfa(!Database::query('SELECT id FROM invite_codes WHERE code = ?', [$failedCode])->fetch(),
        'A failed email must leave no usable code');
    $send('revoke@example.test');
    expectMfa(flash_get('success') === 'invite_email_sent' && $count() === 3, 'A complete send must report success');
    $revocableCode = $codeFromBody($sender->attempts['revoke@example.test'][1]);
    $_POST = $post + ['invite_code' => $revocableCode];
    expectMfa(mfaFixtureAction($sender->deleteInvite(...)) === '/settings' && $count() === 2,
        'The inviter must be able to revoke the longer email code from Settings');

    $_GET = [];
    $_SESSION = ['csrf_token' => 'fixture-csrf'];
    $_POST = $post + ['invite_code' => $sentCode, 'username' => 'emailedpeer',
        'email' => 'first@example.test', 'password' => FIXTURE_PASSWORD];
    expectMfa(mfaFixtureAction($registration->register(...)) === '/verify-email',
        'The mailed code must register its first holder');
    $used = Database::query('SELECT creator_id, used_by, used_at FROM invite_codes WHERE code = ?', [$sentCode])->fetch();
    expectMfa((int)$used->creator_id === 2 && (int)$used->used_by === (int)User::findByEmail('first@example.test')->id
        && $used->used_at !== null, 'Even optional invitations must preserve the referral and consume the code');
    $_POST['username'] = 'anotherpeer';
    $_POST['email'] = 'another@example.test';
    expectMfa(mfaFixtureAction($registration->register(...)) === '/register' && flash_get('error') === 'invalid_invite'
        && !User::findByEmail('another@example.test'), 'A consumed mail code must not register another account');
    session_write_close();
    echo "Invitation mail validation, quota, failure recovery, mounted URL, registration prefill and single use passed\n";
    exit;
}

if ($mode === 'invitation') {
    session_start();
    $_SERVER['REMOTE_ADDR'] = '192.0.2.12';
    $_SESSION = ['csrf_token' => 'fixture-csrf'];
    $_COOKIE = [];
    $_POST = ['csrf_token' => 'fixture-csrf', 'invite_code' => '1000-2000',
        'username' => 'invitedpeer', 'email' => 'invited@example.test', 'password' => FIXTURE_PASSWORD];
    Database::query("INSERT INTO invite_codes (code, creator_id) VALUES ('1000-2000', 1)");
    $controller = new MfaFixtureController();
    $pdo->exec("CREATE TRIGGER fixture_refuse_invitation_update BEFORE UPDATE ON invite_codes FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture blocked invitation update'");
    try {
        $controller->register();
        throw new LogicException('Expected the configured invitation update failure');
    } catch (PDOException $failure) {
        expectMfa($failure->getCode() === '45000', 'Expected the simulated invitation storage failure');
    } finally {
        $pdo->exec('DROP TRIGGER fixture_refuse_invitation_update');
    }
    expectMfa(!User::findByEmail('invited@example.test'), 'A failed invitation write must roll back the new account');
    expectMfa(!$pdo->inTransaction(), 'Registration must release its transaction on failure');
    expectMfa(mfaFixtureAction($controller->register(...)) === '/verify-email',
        'The invited member must be able to retry after a rolled-back write');
    $invite = Database::query("SELECT used_by, used_at FROM invite_codes WHERE code = '1000-2000'")->fetch();
    expectMfa((int)$invite->used_by === (int)User::findByEmail('invited@example.test')->id && $invite->used_at !== null,
        'The committed invitation must link the account and record when it was used');
    Database::query('DELETE FROM users WHERE id = ?', [$invite->used_by]);
    $retained = Database::query("SELECT used_by, used_at FROM invite_codes WHERE code = '1000-2000'")->fetch();
    expectMfa($retained->used_by === null && $retained->used_at === $invite->used_at,
        'Deleting the invitee must preserve the consumption timestamp');
    $_SESSION = ['csrf_token' => 'fixture-csrf'];
    $_POST['username'] = 'anotherpeer';
    $_POST['email'] = 'another@example.test';
    expectMfa(mfaFixtureAction($controller->register(...)) === '/register'
        && ($_SESSION['_flash']['error'] ?? null) === 'invalid_invite'
        && !User::findByEmail('another@example.test'), 'An invitation with a consumption timestamp must stay unusable');

    Database::query("INSERT INTO invite_codes (code, creator_id) VALUES ('2000-3000', 1)");
    $pdo->beginTransaction();
    $worker = null;
    try {
        Database::query("UPDATE invite_codes SET used_by = 2, used_at = NOW() WHERE code = '2000-3000'");
        $worker = proc_open(
            [PHP_BINARY, '-d', 'pdo_mysql.default_socket=/run/mysqld/mysqld.sock', __FILE__, 'invitation-worker'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes
        );
        expectMfa(is_resource($worker), 'Could not start the independent registration connection');
        stream_set_timeout($pipes[1], 10);
        expectMfa(trim((string)fgets($pipes[1])) === 'ready', 'The registration connection must reach the barrier');
        $deadline = microtime(true) + 5;
        do {
            $waiting = (int)Database::query(
                "SELECT COUNT(*) FROM information_schema.PROCESSLIST
                 WHERE ID <> CONNECTION_ID() AND DB = DATABASE() AND INFO LIKE '%invite_codes%'"
            )->fetchColumn();
            if ($waiting > 0) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        expectMfa($waiting > 0, 'The other registration must reach the invitation while its row is locked');
        $pdo->commit();
        expectMfa(trim((string)fgets($pipes[1])) === 'unavailable', 'A registration must respect another connection’s committed claim');
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (is_resource($worker)) {
            fclose($pipes[1]);
            proc_close($worker);
        }
    }
    expectMfa(!User::findByEmail('contender@example.test'), 'An unavailable invitation must not create an account');

    Setting::set('invite_code_required', '0');
    $_SESSION = ['csrf_token' => 'fixture-csrf'];
    $_POST = ['csrf_token' => 'fixture-csrf',
        'username' => 'publicmember', 'email' => 'publicmember@example.test', 'password' => FIXTURE_PASSWORD];
    expectMfa(mfaFixtureAction($controller->register(...)) === '/verify-email' && User::findByEmail('publicmember@example.test'),
        'An installation with open registration must still accept members without an invitation');
    session_write_close();
    echo "Invitation rollback, authorized retry, durable consumption and competing claim passed\n";
    exit;
}

if ($mode === 'settings') {
    session_start();
    DisplayPreferences::save(['language' => 'fr', 'date_format' => 'locale', 'time_format' => '24h']);
    $controller = new MfaFixtureSettings();
    $starter = Auth::registerLoginSession(2, '192.0.2.12', 'fixture browser');
    $other = Auth::registerLoginSession(2, '192.0.2.13', 'fixture second browser');
    $_SERVER['REMOTE_ADDR'] = '192.0.2.12';
    $_SESSION = ['csrf_token' => 'fixture-csrf', 'user_id' => 2, 'auth_session_token' => $starter, 'last_activity_touch_at' => time()];
    $_POST = ['csrf_token' => 'fixture-csrf', 'password' => 'fixture-wrong-password', 'email' => 'changed@example.test'];
    expectMfa(mfaFixtureAction($controller->saveAccountEmail(...)) === '/settings' && $controller->deliveredCode === null,
        'Starting an email change must require the current password');
    $_POST['password'] = FIXTURE_PASSWORD;
    expectMfa(mfaFixtureAction($controller->saveAccountEmail(...)) === '/settings' && is_string($controller->deliveredCode),
        'The verified password must allow an email change challenge to be delivered');
    expectMfa($controller->subject === 'Confirmez votre nouvelle adresse Causette'
        && str_contains($controller->body ?? '', 'Votre code de confirmation est <b>')
        && str_contains($controller->body ?? '', 'valable 10 minutes'),
        'The change confirmation must inherit the site language and preserve the validity period');
    $pendingEmail = $_SESSION;
    $_SESSION = ['csrf_token' => 'fixture-csrf', 'user_id' => 2, 'auth_session_token' => $other, 'last_activity_touch_at' => time()];
    $_POST = ['csrf_token' => 'fixture-csrf', 'code' => $controller->deliveredCode];
    expectMfa(mfaFixtureAction($controller->verifyAccountEmailChange(...)) === '/settings' && User::find(2)->email === 'peer@example.test',
        'A separate settings session must not be able to use the pending email verification code');
    $_SESSION = $pendingEmail;
    $oldLink = AccountPassword::issueReset(2, 'peer@example.test');
    expectMfa(is_string($oldLink), 'The current email must support a reset request before the change.');
    expectMfa(mfaFixtureAction($controller->verifyAccountEmailChange(...)) === '/settings' && User::find(2)->email === 'changed@example.test'
        && Setting::get('auth_challenge_email_change_2') === null, 'The issuing session must be able to verify the new email once');
    expectMfa(!AccountPassword::reset($oldLink, 'fixture-only-replacement', false)
        && AccountPassword::issueReset(2, 'peer@example.test') === null, 'An email change must invalidate links for the previous address.');

    $_POST = ['csrf_token' => 'fixture-csrf', 'password' => FIXTURE_PASSWORD];
    expectMfa(mfaFixtureAction($controller->totpSetupBegin(...)) === '/settings' && isset($_SESSION['totp_setup_secret']),
        'Reauthentication must allow creating an authenticator enrollment challenge');
    $secret = $_SESSION['totp_setup_secret'];
    $code = TOTP::getCode($secret);
    $_POST = ['csrf_token' => 'fixture-csrf', 'totp_code' => $code];
    expectMfa(mfaFixtureAction($controller->totpSetupConfirm(...)) === '/settings' && count($_SESSION['totp_recovery_codes'] ?? []) === 8,
        'Authenticated enrollment must confirm the secret and issue eight recovery codes');
    expectMfa(Setting::get('auth_challenge_totp_setup_2') === null && !(new TOTPTwoFAProvider())->verifyCode(2, $code, []),
        'The enrollment proof must be consumed and the enrollment TOTP step must not be reusable');
    $_POST = ['csrf_token' => 'fixture-csrf', 'password' => FIXTURE_PASSWORD, 'frequency' => 'trusted'];
    expectMfa(mfaFixtureAction($controller->saveTwofaFrequency(...)) === '/settings' && Setting::get('twofa_frequency_2') === 'trusted',
        'A regular enrolled account must be able to opt in to browser trust after reauthentication');
    $_POST = ['csrf_token' => 'fixture-csrf', 'password' => FIXTURE_PASSWORD];
    expectMfa(mfaFixtureAction($controller->totpDisable(...)) === '/settings' && !(new TOTPTwoFAProvider())->isAvailable(2),
        'A verified password must allow removing the authenticator and its associated state');
    session_write_close();
    echo "Settings email verification, authenticator enrollment, preferences and removal passed\n";
    exit;
}

$secret = TOTP::generateSecret();
Database::query('INSERT INTO totp_secrets (user_id, secret_encrypted, confirmed_at) VALUES (2, ?, NOW())', [TOTP::encrypt($secret)]);
if ($mode === 'budget') {
    $controller = new MfaFixtureController();
    $_SERVER['REMOTE_ADDR'] = '192.0.2.12';
    $_SESSION = ['csrf_token' => 'fixture-csrf'];
    $_COOKIE = [];
    $_POST = ['csrf_token' => 'fixture-csrf', 'identifier' => 'fixturepeer', 'password' => FIXTURE_PASSWORD];
    expectMfa(mfaFixtureAction($controller->login(...)) === '/2fa', 'A new browser must reach the authenticator challenge');

    $_POST = ['csrf_token' => 'fixture-csrf', 'code' => 'bad!'];
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        $route = mfaFixtureAction($controller->verify2FA(...));
    }
    expectMfa($route === '/login' && !isset($_SESSION['2fa_pending_user']), 'Five invalid submissions must exhaust the challenge');

    $account = User::find(2);
    $second = AuthChallenge::begin($account, AuthChallenge::LOGIN, '192.0.2.13');
    expectMfa(is_string($second), 'The user may start a new challenge within the issuance budget');
    $neverAllow = static fn () => false;
    for ($attempt = 1; $attempt <= 5; $attempt++) {
        AuthChallenge::attempt($account, AuthChallenge::LOGIN, $second, '192.0.2.13', $neverAllow);
    }
    $third = AuthChallenge::begin($account, AuthChallenge::LOGIN, '192.0.2.14');
    expectMfa(is_string($third), 'A third challenge may be issued');
    $mustNotCheck = static fn () => throw new LogicException('Exhausted budget must not run the factor verifier');
    expectMfa(AuthChallenge::attempt($account, AuthChallenge::LOGIN, $third, '192.0.2.14', $mustNotCheck) === null,
        'Fresh challenges and different addresses must not reset the account verification limit');
    expectMfa(AuthChallenge::begin($account, AuthChallenge::LOGIN, '192.0.2.15') === null,
        'Fresh addresses must not reset the account issuance limit');

    $email = AuthChallenge::begin($account, AuthChallenge::VERIFY_EMAIL, '192.0.2.12', '654321');
    $record = AuthChallenge::active($account, AuthChallenge::VERIFY_EMAIL, $email);
    $record['expires'] = time() - 1;
    Setting::set('auth_challenge_email_2', json_encode($record));
    expectMfa(AuthChallenge::attempt($account, AuthChallenge::VERIFY_EMAIL, $email, '192.0.2.12', $mustNotCheck) === null,
        'An expired code must be refused before the verifier is called');
    echo "Challenge exhaustion, expiry and account-wide limits across browsers and networks passed\n";
    exit;
}

$provider = new TOTPTwoFAProvider();
$code = TOTP::getCode($secret);
expectMfa($provider->verifyCode(2, $code, []), 'The synthetic account must accept a valid first authenticator code');
expectMfa((int)Setting::get('auth_totp_step_2') > 0, 'An accepted authenticator code must advance persisted replay protection');
expectMfa(!$provider->verifyCode(2, $code, []), 'The accepted authenticator code must not be reused');
$recovery = TOTP::generateRecoveryCodes(1)[0];
Database::query('INSERT INTO totp_recovery_codes (user_id, code_hash) VALUES (2, ?)', [hash('sha256', $recovery)]);
$workers = [];
for ($index = 0; $index < 2; $index++) {
    $process = proc_open(
        [PHP_BINARY, '-d', 'pdo_mysql.default_socket=' . ini_get('pdo_mysql.default_socket'),
            '-d', 'display_errors=stderr', __FILE__, 'recovery-worker'],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $pipes,
    );
    expectMfa(is_resource($process), 'Could not start recovery fixture client');
    $workers[] = [$process, $pipes];
}
foreach ($workers as [, $pipes]) {
    stream_set_timeout($pipes[1], 10);
    expectMfa(trim((string)fgets($pipes[1])) === 'ready', 'Both recovery fixture clients must reach the barrier');
}
$results = [];
foreach ($workers as [, $pipes]) {
    fwrite($pipes[0], $recovery . PHP_EOL);
    fclose($pipes[0]);
}
foreach ($workers as [$process, $pipes]) {
    $results[] = trim((string)fgets($pipes[1]));
    $diagnostic = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    expectMfa(proc_close($process) === 0, 'Recovery fixture client failed' . ($diagnostic === '' ? '' : ': ' . $diagnostic));
}
sort($results);
expectMfa($results === ['accepted', 'refused'], 'Exactly one concurrent recovery submission must be accepted');
echo "TOTP persistence, replay refusal and atomic recovery-code consumption passed\n";
