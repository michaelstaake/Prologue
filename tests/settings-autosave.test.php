<?php

declare(strict_types=1);

require_once __DIR__ . '/../public_html/app/core/Controller.php';
require_once __DIR__ . '/../public_html/app/controllers/AdminController.php';

final class SettingsFixtureResponse extends RuntimeException
{
    public function __construct(public array $body, int $status)
    {
        parent::__construct('Settings response', $status);
    }
}

final class SettingsFixtureController extends AdminController
{
    protected function redirect($url): never
    {
        throw new SettingsFixtureResponse(['redirect' => $url], 302);
    }

    protected function json($data, $status = 200): never
    {
        throw new SettingsFixtureResponse($data, $status);
    }
}

final class Auth
{
    public static ?string $role = 'admin';

    public static function requireAuth(): void
    {
        if (self::$role === null) {
            ErrorHandler::abort(401);
        }
    }

    public static function user(): object
    {
        return (object)['id' => 1, 'role' => self::$role];
    }

    public static function csrfValidate(int $status = 403): void
    {
        if (($_POST['csrf_token'] ?? null) !== 'fixture-token') {
            ErrorHandler::abort($status);
        }
    }
}

final class ErrorHandler
{
    public static function abort(int $status): never
    {
        throw new SettingsFixtureResponse([], $status);
    }
}

final class Setting
{
    public static array $values = [];

    public static function get(string $key): ?string
    {
        return self::$values[$key] ?? null;
    }

    public static function setMany(array $values): void
    {
        self::$values = array_replace(self::$values, $values);
    }

    public static function set(string $key, string $value): void
    {
        self::$values[$key] = $value;
    }
}

function saveSettings(string $action = 'saveAttachmentSettings'): SettingsFixtureResponse
{
    try {
        (new SettingsFixtureController())->$action();
        throw new LogicException('Expected a settings response');
    } catch (SettingsFixtureResponse $response) {
        return $response;
    }
}

function expectSettings(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

require_once __DIR__ . '/../public_html/app/core/Model.php';
require_once __DIR__ . '/../public_html/app/models/Attachment.php';

$_SERVER['HTTP_X_CAUSETTE_SETTINGS'] = 'autosave';
$_POST = ['csrf_token' => 'fixture-token', 'type_pdf' => '1', 'attachments_expiry_hours' => '24'];
$saved = saveSettings();
expectSettings($saved->getCode() === 200 && ($saved->body['success'] ?? false), 'A saved setting must be acknowledged as JSON.');
expectSettings(Setting::$values['attachments_accepted_file_types'] === 'pdf', 'The selection must persist.');

foreach ([['member', 'fixture-token', '24', 403], [null, 'fixture-token', '24', 401],
          ['admin', 'invalid', '24', 403], ['admin', 'fixture-token', 'invalid', 422]] as [$role, $token, $hours, $status]) {
    Auth::$role = $role;
    $_POST = ['csrf_token' => $token, 'type_zip' => '1', 'attachments_expiry_hours' => $hours];
    expectSettings(saveSettings()->getCode() === $status, 'Rejected requests must report failure.');
    expectSettings(Setting::$values['attachments_accepted_file_types'] === 'pdf', 'Rejected requests must preserve stored settings.');
}

unset($_SERVER['HTTP_X_CAUSETTE_SETTINGS']);
$_POST = ['csrf_token' => 'fixture-token', 'type_zip' => '1', 'attachments_expiry_hours' => '24'];
expectSettings(saveSettings()->getCode() === 302 && ($_SESSION['_flash']['success'] ?? null) === 'attachments_saved',
    'The ordinary form must still persist settings and redirect with its standard feedback.');

$_SERVER['HTTP_X_CAUSETTE_SETTINGS'] = 'autosave';
$_POST = ['csrf_token' => 'fixture-token', 'type_webm' => '1', 'type_mkv' => '1', 'attachments_expiry_hours' => '24'];
expectSettings(saveSettings()->getCode() === 200 && Attachment::acceptedExtensions() === ['webm', 'mkv'],
    'The administrator can enable WebM and MKV for both upload entry points.');

Setting::$values['invite_code_required'] = '1';
Setting::$values['invite_codes_per_user'] = '9';
$_POST = ['csrf_token' => 'fixture-token', 'settings_changed' => ['invites_enabled'], 'invite_codes_per_user' => '3'];
$accountSave = saveSettings('saveAccountSettings');
expectSettings($accountSave->getCode() === 200 && Setting::$values['invites_enabled'] === '0', 'The changed checkbox must be saved.');
expectSettings(Setting::$values['invite_code_required'] === '1' && Setting::$values['invite_codes_per_user'] === '9',
    'An autosave must preserve newer stored values of fields that the submitted form did not change.');

foreach (['', '-1', '101', 'invalid', ['0']] as $invalidQuota) {
    $_POST = ['csrf_token' => 'fixture-token', 'settings_changed' => ['invite_codes_per_user'], 'invite_codes_per_user' => $invalidQuota];
    expectSettings(saveSettings('saveAccountSettings')->getCode() === 422, 'Invalid invitation quotas must be rejected.');
    expectSettings(Setting::$values['invite_codes_per_user'] === '9', 'An invalid quota must not enable unlimited invitations.');
}
$_POST['invite_codes_per_user'] = '0';
expectSettings(saveSettings('saveAccountSettings')->getCode() === 200 && Setting::$values['invite_codes_per_user'] === '0',
    'A deliberate zero invitation quota is saved.');

Setting::$values['push_vapid_public_key'] = 'fixture-public-key';
Setting::$values['push_vapid_private_key'] = 'fixture-protected-secret';
$_POST = ['csrf_token' => 'fixture-token', 'push_provider_policy_present' => '1', 'push_allowed_providers' => ['unknown']];
expectSettings(saveSettings('savePushSettings')->getCode() === 422, 'Invalid provider choices must report failure without a redirect.');
$_POST['push_allowed_providers'] = ['chromium'];
$pushSaved = saveSettings('savePushSettings');
expectSettings($pushSaved->getCode() === 200 && ($pushSaved->body['success'] ?? false), 'A valid provider policy can be saved on its own.');
expectSettings(Setting::$values['push_allowed_providers'] === 'chromium'
    && Setting::$values['push_vapid_public_key'] === 'fixture-public-key'
    && Setting::$values['push_vapid_private_key'] === 'fixture-protected-secret', 'A provider-only save must preserve both VAPID keys.');

unset($_SERVER['HTTP_X_CAUSETTE_SETTINGS']);
expectSettings(method_exists(AdminController::class, 'saveInterfaceStyle'), 'The administration must expose a reversible interface setting.');
$_POST = ['csrf_token' => 'fixture-token', 'interface_style' => 'modern'];
expectSettings(saveSettings('saveInterfaceStyle')->body === ['redirect' => '/settings']
    && Setting::$values['interface_style'] === 'modern', 'An administrator can enable the modern interface on a full page load.');
foreach ([['member', 'fixture-token', 'classic', 403], [null, 'fixture-token', 'classic', 401],
          ['admin', 'invalid', 'classic', 403], ['admin', 'fixture-token', 'unknown', 400],
          ['admin', 'fixture-token', ['classic'], 400]] as [$role, $token, $style, $status]) {
    Auth::$role = $role;
    $_POST = ['csrf_token' => $token, 'interface_style' => $style];
    expectSettings(saveSettings('saveInterfaceStyle')->getCode() === $status
        && Setting::$values['interface_style'] === 'modern', 'Rejected interface changes must preserve the saved style.');
}
$_POST = ['csrf_token' => 'fixture-token', 'interface_style' => 'classic'];
expectSettings(saveSettings('saveInterfaceStyle')->getCode() === 302
    && Setting::$values['interface_style'] === 'classic', 'An administrator can restore the classic interface.');
echo "Settings autosave response and authorization verified.\n";
