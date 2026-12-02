<?php
require_once __DIR__ . '/../modules/2fa/totp/TOTP.php';
require_once __DIR__ . '/../../vendor/phpqrcode/qrcode.php';
require_once __DIR__ . '/../core/AuthChallenge.php';
require_once __DIR__ . '/../core/MailDelivery.php';
require_once __DIR__ . '/../core/CallVideoPreferences.php';

use Causette\Calls\CallVideoPreferences;
use Causette\Localization\DisplayPreferences;
use Causette\Mail\MailDelivery;
use Causette\Security\AuthChallenge;
use Causette\Security\BrowserSession;

class SettingsController extends Controller {
    public function saveCallVideoPreference(): void {
        Auth::requireAuth();
        Auth::csrfValidate(403);
        $user = Auth::user();
        $media = $_POST['media'] ?? null;
        $quality = $_POST['quality'] ?? null;
        $isAjax = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
        if (!CallVideoPreferences::save((int)$user->id, $media, $quality)) {
            if ($isAjax) {
                $this->json(['error' => 'invalid_video_quality'], 400);
            }
            $this->flash('error', 'invalid_video_quality');
            $this->redirect('/settings');
        }
        if ($isAjax) {
            $this->json(['success' => true, 'quality' => $quality]);
        }
        $this->flash('success', 'call_video_quality_saved');
        $this->redirect('/settings');
    }

    public function saveDisplayPreferences(): void {
        Auth::requireAuth();
        $user = Auth::user();
        Auth::csrfValidate(403);
        if (!DisplayPreferences::save($_POST, (int)$user->id, $this->changedSettings())) {
            ErrorHandler::abort(400, 'Invalid display preferences');
        }

        $applied = $this->isSettingsAutosave() ? DisplayPreferences::appliedTo((int)$user->id) : [];
        $this->settingsSaveResult('preferences_saved', applied: $applied);
    }

    public function index() {
        Auth::requireAuth();
        $user = Auth::user();
        $isAdmin = strtolower((string)($user->role ?? '')) === 'admin';
        $userId = (int)$user->id;
        $settingPrefix = $userId;

        // --- Account data (all users) ---

        $emailChallenge = AuthChallenge::active($user, AuthChallenge::CHANGE_EMAIL, $_SESSION['email_change_challenge'] ?? '');
        $pendingEmailChange = $emailChallenge === null ? null : (object) [
            'new_email' => $emailChallenge['context'],
            'seconds_remaining' => max(0, $emailChallenge['expires'] - time()),
        ];

        $browserNotif = (string)(Setting::get('browser_notifications_' . $settingPrefix) ?? '0');
        $webPushNotif = (string)(Setting::get('web_push_notifications_' . $settingPrefix) ?? '0');
        $pokeSoundNotif = (string)(
            Setting::get('sound_poke_' . $settingPrefix)
            ?? Setting::get('sound_friend_request_' . $settingPrefix)
            ?? '1'
        );
        $newMessageSoundNotif = (string)(Setting::get('sound_new_message_' . $settingPrefix) ?? '1');
        $otherNotificationSoundNotif = (string)(Setting::get('sound_other_notifications_' . $settingPrefix) ?? '1');
        $outgoingCallRingSoundNotif = (string)(Setting::get('sound_outgoing_call_ring_' . $settingPrefix) ?? '1');

        $usernameChangeAvailableAt = $this->usernameChangeAvailableAt($user);

        $invitesEnabled = (string)(Setting::get('invites_enabled') ?? '1') === '1';
        $inviteLimit = Setting::inviteCodesPerUser();
        $invites = [];
        if ($invitesEnabled) {
            $invites = Database::query("SELECT ic.code, ic.used_by, u.username AS used_by_username, ic.used_at, ic.created_at FROM invite_codes ic LEFT JOIN users u ON u.id = ic.used_by WHERE ic.creator_id = ? ORDER BY ic.created_at DESC", [$userId])->fetchAll();
        }
        $inviteCount = count($invites);

        $currentSessionDigest = BrowserSession::sessionDigest($_SESSION['auth_session_token'] ?? null);
        $sessions = User::getActiveSessions($userId);
        foreach ($sessions as $session) {
            $session->is_current = $currentSessionDigest !== null && hash_equals($currentSessionDigest, (string)$session->session_token);
            unset($session->session_token);
        }

        $userTimezone = (string)(Setting::get('timezone_' . $settingPrefix) ?? 'UTC+0');
        $timezoneEntries = TimezoneCatalog::getEntries();
        $selectedTimezoneEntry = TimezoneCatalog::findEntryByOffset($userTimezone);
        $topLoadingBarEnabled = (string)(Setting::get('top_loading_bar_enabled_' . $settingPrefix) ?? '1') === '1';
        $systemMessagesAutoCombineEnabled = (string)(Setting::get('system_messages_auto_combine_' . $settingPrefix) ?? '1') === '1';
        $fontSizePreference = (string)(Setting::get('font_size_' . $settingPrefix) ?? 'default');
        if (!in_array($fontSizePreference, ['default', 'large'], true)) {
            $fontSizePreference = 'default';
        }

        // TOTP 2FA data
        $totpEnabled = (bool)Database::query(
            "SELECT id FROM totp_secrets WHERE user_id = ? AND confirmed_at IS NOT NULL",
            [$userId]
        )->fetch();

        $totpSetupPending = !$totpEnabled && isset($_SESSION['totp_setup_secret']) && AuthChallenge::active(
            $user, AuthChallenge::ENROLL_TOTP, $_SESSION['totp_setup_challenge'] ?? '',
        ) !== null;
        if (!$totpSetupPending) {
            unset($_SESSION['totp_setup_secret'], $_SESSION['totp_setup_challenge']);
        }

        $totpRecoveryCodesRemaining = 0;
        if ($totpEnabled) {
            $totpRecoveryCodesRemaining = (int)Database::query(
                "SELECT COUNT(*) FROM totp_recovery_codes WHERE user_id = ? AND used_at IS NULL",
                [$userId]
            )->fetchColumn();
        }

        $totpQrDataUri = '';
        $totpSecretDisplay = '';
        if ($totpSetupPending) {
            $secret = $_SESSION['totp_setup_secret'];
            $totpSecretDisplay = $secret;
            $uri = TOTP::getProvisioningUri($secret, $user->email, 'Causette');
            ob_start();
            $qr = new QRCode($uri, ['s' => 'qrm', 'sf' => 6]);
            $image = $qr->render_image();
            imagepng($image);
            $pngData = ob_get_clean();
            $totpQrDataUri = 'data:image/png;base64,' . base64_encode($pngData);
        }

        $totpRecoveryCodes = $_SESSION['totp_recovery_codes'] ?? null;
        if ($totpRecoveryCodes !== null) {
            unset($_SESSION['totp_recovery_codes']);
        }

        $twofaFrequency = (string)(Setting::get('twofa_frequency_' . $userId) ?? 'always');

        $viewData = [
            'user' => $user,
            'isAdmin' => $isAdmin,
            'csrf' => $this->csrfToken(),
            'app_version' => APP_VERSION,
            'database_version' => Setting::get('database_version'),
            'browserNotif' => (int)$browserNotif,
            'webPushNotif' => (int)$webPushNotif,
            'pokeSoundNotif' => (int)$pokeSoundNotif,
            'newMessageSoundNotif' => (int)$newMessageSoundNotif,
            'otherNotificationSoundNotif' => (int)$otherNotificationSoundNotif,
            'outgoingCallRingSoundNotif' => (int)$outgoingCallRingSoundNotif,
            'userTimezone' => $userTimezone,
            'timezoneEntries' => $timezoneEntries,
            'selectedTimezoneLabel' => (string)($selectedTimezoneEntry['label'] ?? ('UTC (' . $userTimezone . ')')),
            'topLoadingBarEnabled' => $topLoadingBarEnabled,
            'systemMessagesAutoCombineEnabled' => $systemMessagesAutoCombineEnabled,
            'fontSizePreference' => $fontSizePreference,
            'usernameCanChangeNow' => $usernameChangeAvailableAt === null,
            'usernameChangeAvailableAt' => $usernameChangeAvailableAt,
            'invitesEnabled' => $invitesEnabled,
            'inviteLimit' => $inviteLimit,
            'inviteCount' => $inviteCount,
            'invites' => $invites,
            'sessions' => $sessions,
            'pendingEmailChange' => $pendingEmailChange,
            'totpEnabled' => $totpEnabled,
            'totpSetupPending' => $totpSetupPending,
            'totpQrDataUri' => $totpQrDataUri,
            'totpSecretDisplay' => $totpSecretDisplay,
            'totpRecoveryCodesRemaining' => $totpRecoveryCodesRemaining,
            'totpRecoveryCodes' => $totpRecoveryCodes,
            'twofaFrequency' => $twofaFrequency,
        ];

        // --- Admin data ---

        if ($isAdmin) {
            $pendingReportCount = (int)Database::query(
                "SELECT COUNT(*) FROM reports WHERE status = 'pending'"
            )->fetchColumn();

            $bruteForceProtection = $this->getBruteForceProtectionData();
            $storageRoot = $this->storageRoot();

            $storageStatsLastRecalculatedAt = trim((string)(Setting::get('storage_stats_last_recalculated_at') ?? ''));
            $hasStorageStats = $storageStatsLastRecalculatedAt !== '';

            $storageTotalBytes = $hasStorageStats ? max(0, (int)(Setting::get('storage_total_bytes_cached') ?? 0)) : null;
            $storageDedupSavedBytes = $hasStorageStats ? max(0, (int)(Setting::get('storage_dedup_saved_bytes_cached') ?? 0)) : null;

            $storageDedupSavedPercent = null;
            if ($hasStorageStats && $storageTotalBytes !== null && $storageDedupSavedBytes !== null) {
                $withoutDedupBytes = $storageTotalBytes + $storageDedupSavedBytes;
                $storageDedupSavedPercent = $withoutDedupBytes > 0
                    ? (($storageDedupSavedBytes / $withoutDedupBytes) * 100)
                    : 0.0;
            }

            $groupChatQuery = "SELECT id, title, chat_number FROM chats WHERE type = 'group'";
            if (Chat::supportsSoftDelete()) {
                $groupChatQuery .= " AND deleted_at IS NULL";
            }
            $groupChatQuery .= " ORDER BY title ASC, created_at DESC";
            $allGroupChats = Database::query($groupChatQuery)->fetchAll();
            $newUserAutoJoinGroup = (string)(Setting::get('new_user_auto_join_group') ?? '');

            $viewData = array_merge($viewData, [
                'pendingReportCount' => $pendingReportCount,
                'interfaceStyleModern' => Setting::get('interface_style') === 'modern',
                'announcement_message' => (string)(Setting::get('announcement_message') ?? ''),
                'announcement_style' => (string)(Setting::get('announcement_style') ?? 'orange'),
                'mail_transport' => MailDelivery::transport(),
                'mail_host' => Setting::get('mail_host') ?? '',
                'mail_port' => Setting::get('mail_port') ?? '587',
                'mail_user' => Setting::get('mail_user') ?? '',
                'mail_from' => Setting::get('mail_from') ?? '',
                'mail_from_name' => Setting::get('mail_from_name') ?? '',
                'invite_code_required' => (string)(Setting::get('invite_code_required') ?? '1') === '1',
                'admin_invites_enabled' => (string)(Setting::get('invites_enabled') ?? '1') === '1',
                'invite_codes_per_user' => $inviteLimit,
                'email_verification_required' => (string)(Setting::get('email_verification_required') ?? '1') === '1',
                'attachments_accepted_file_types' => (string)(Setting::get('attachments_accepted_file_types') ?? 'png,jpg'),
                'attachments_maximum_file_size_mb' => (int)(Setting::get('attachments_maximum_file_size_mb') ?? 10),
                'attachments_expiry_enabled' => Setting::get('attachments_expiry_enabled') !== '0',
                'attachments_expiry_hours' => Attachment::expiryHoursSetting(),
                'error_display' => (string)(Setting::get('error_display') ?? '0') === '1',
                'attachment_logging' => (string)(Setting::get('attachment_logging') ?? '0') === '1',
                'new_user_notification' => (string)(Setting::get('new_user_notification') ?? '0') === '1',
                'all_group_chats' => $allGroupChats,
                'new_user_auto_join_group' => $newUserAutoJoinGroup,
                'failed_login_attempts_24h' => $bruteForceProtection['failed_login_attempts_24h'],
                'failed_registration_attempts_24h' => $bruteForceProtection['failed_registration_attempts_24h'],
                'active_banned_ips' => $bruteForceProtection['active_banned_ips'],
                'captcha_provider' => (string)(Setting::get('captcha_provider') ?? ''),
                'captcha_site_key' => (string)(Setting::get('captcha_site_key') ?? ''),
                'push_vapid_public_key' => (string)(Setting::get('push_vapid_public_key') ?? ''),
                'push_vapid_configured' => WebPushService::isConfigured(),
                'push_allowed_providers' => WebPushService::allowedProviders(),
                'storage_writable' => is_dir($storageRoot) && is_writable($storageRoot),
                'storage_total_size_label' => $hasStorageStats && $storageTotalBytes !== null ? $this->formatBytes($storageTotalBytes) : 'N/A',
                'storage_dedup_saved_label' => $hasStorageStats && $storageDedupSavedBytes !== null && $storageDedupSavedPercent !== null
                    ? ($this->formatBytes($storageDedupSavedBytes) . ' (' . number_format($storageDedupSavedPercent, 2) . '%)')
                    : 'N/A',
                'storage_stats_last_recalculated_label' => $this->formatLastRecalculatedLabel($storageStatsLastRecalculatedAt),
                'php_version' => PHP_VERSION,
                'php_ext_fileinfo' => extension_loaded('fileinfo'),
                'php_ext_gd' => extension_loaded('gd'),
                'php_ext_mbstring' => extension_loaded('mbstring'),
                'php_file_uploads' => (bool)ini_get('file_uploads'),
                'php_upload_max_filesize' => ini_get('upload_max_filesize'),
                'php_post_max_size' => ini_get('post_max_size'),
                'php_memory_limit' => ini_get('memory_limit'),
            ]);
        }

        $this->view('settings', $viewData);
    }

    private function usernameChangeAvailableAt($user) {
        if (!$user || empty($user->username_changed_at)) {
            return null;
        }

        $changedAt = strtotime((string)$user->username_changed_at);
        if ($changedAt === false) {
            return null;
        }

        $availableAt = strtotime('+30 days', $changedAt);
        if ($availableAt === false || time() >= $availableAt) {
            return null;
        }

        return gmdate('Y-m-d H:i:s', $availableAt);
    }

    private function storageRoot(): string {
        return rtrim((string)(defined('STORAGE_FILESYSTEM_ROOT') ? STORAGE_FILESYSTEM_ROOT : (dirname(__DIR__, 3) . '/storage')), '/');
    }

    private function formatBytes(int $bytes): string {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }

        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = (float)$bytes;
        foreach ($units as $unit) {
            $value /= 1024;
            if ($value < 1024 || $unit === 'TB') {
                return number_format($value, 2) . ' ' . $unit;
            }
        }

        return number_format($bytes) . ' B';
    }

    private function formatLastRecalculatedLabel(string $raw): string {
        if ($raw === '') {
            return 'N/A';
        }

        try {
            $dateTime = new DateTimeImmutable($raw, new DateTimeZone('UTC'));
            return 'Last recalculated ' . $dateTime->format('Y-m-d H:i:s') . ' UTC';
        } catch (Throwable $exception) {
            return 'Last recalculated ' . $raw;
        }
    }

    private function getBruteForceProtectionData() {
        $result = [
            'failed_login_attempts_24h' => 0,
            'failed_registration_attempts_24h' => 0,
            'active_banned_ips' => [],
        ];

        try {
            $result['failed_login_attempts_24h'] = (int)Database::query(
                "SELECT COUNT(*) FROM auth_attempt_limits WHERE action_type = 'login_failed' AND created_at >= (NOW() - INTERVAL 24 HOUR)"
            )->fetchColumn();

            $result['failed_registration_attempts_24h'] = (int)Database::query(
                "SELECT COUNT(*) FROM auth_attempt_limits WHERE action_type = 'register_invite_failed' AND created_at >= (NOW() - INTERVAL 24 HOUR)"
            )->fetchColumn();

            $result['active_banned_ips'] = Database::query(
                "WITH ranked_attempts AS (
                    SELECT
                        ip_address,
                        action_type,
                        created_at,
                        ROW_NUMBER() OVER (
                            PARTITION BY ip_address, action_type
                            ORDER BY created_at DESC
                        ) AS row_num
                    FROM auth_attempt_limits
                    WHERE created_at >= (NOW() - INTERVAL 1 MINUTE)
                ),
                active_action_bans AS (
                    SELECT
                        ip_address,
                        action_type,
                        DATE_ADD(MIN(created_at), INTERVAL 1 MINUTE) AS ban_expires_at
                    FROM ranked_attempts
                    WHERE row_num <= 5
                    GROUP BY ip_address, action_type
                    HAVING COUNT(*) = 5 AND DATE_ADD(MIN(created_at), INTERVAL 1 MINUTE) > NOW()
                )
                SELECT
                    ip_address,
                    CEIL(GREATEST(TIMESTAMPDIFF(SECOND, NOW(), MAX(ban_expires_at)), 0) / 60) AS minutes_left
                FROM active_action_bans
                GROUP BY ip_address
                ORDER BY minutes_left DESC, ip_address ASC"
            )->fetchAll();
        } catch (Throwable $exception) {
            return $result;
        }

        return $result;
    }
}
