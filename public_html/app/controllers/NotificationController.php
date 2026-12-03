<?php

use Causette\Messaging\ThreadReplies;

require_once __DIR__ . '/../core/ThreadReplies.php';

class NotificationController extends Controller {
    private const MAX_SEEN_NOTIFICATIONS = 300;

    private function getSeenSettingKey($userId) {
        return 'notif_seen_' . (int)$userId;
    }

    private function getSidebarStateSettingKey($userId) {
        return 'notif_sidebar_expanded_' . (int)$userId;
    }

    private function getSeenNotificationIds($userId) {
        $raw = Setting::get($this->getSeenSettingKey($userId));
        if (!$raw) {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $normalized = [];
        foreach ($decoded as $value) {
            $id = (int)$value;
            if ($id > 0) {
                $normalized[$id] = true;
            }
        }

        return array_values(array_map('intval', array_keys($normalized)));
    }

    private function saveSeenNotificationIds($userId, $ids) {
        $normalized = [];
        foreach ($ids as $value) {
            $id = (int)$value;
            if ($id > 0) {
                $normalized[$id] = true;
            }
        }

        $uniqueIds = array_values(array_map('intval', array_keys($normalized)));
        if (count($uniqueIds) > self::MAX_SEEN_NOTIFICATIONS) {
            $uniqueIds = array_slice($uniqueIds, -self::MAX_SEEN_NOTIFICATIONS);
        }

        Setting::set($this->getSeenSettingKey($userId), json_encode($uniqueIds));
        return $uniqueIds;
    }

    private function saveSidebarExpanded($userId, $expanded) {
        Setting::set($this->getSidebarStateSettingKey($userId), $expanded ? '1' : '0');
    }

    public function getAll() {
        Auth::requireAuth();
        header('Cache-Control: private, no-store');
        $userId = Auth::user()->id;
        $notifs = Database::query("SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 20", [$userId])->fetchAll();
        $seenIds = $this->getSeenNotificationIds($userId);
        $incomingFriendRequestCount = (int)Database::query(
            "SELECT COUNT(*) FROM friends WHERE friend_id = ? AND status = 'pending'",
            [$userId]
        )->fetchColumn();

        $this->json([
            'notifications' => $this->filterThreadNotices($notifs, (int)$userId),
            'seen_ids' => $seenIds,
            'incoming_friend_request_count' => $incomingFriendRequestCount,
            'csrf_token' => $this->csrfToken()
        ]);
    }

    private function filterThreadNotices(array $notifications, int $userId): array
    {
        $rootsByNotice = [];
        foreach ($notifications as $index => $notice) {
            if ($notice->type === 'message' && preg_match(
                '~\A/c/(?:[0-9]{4}-){3}[0-9]{4}\?thread=([1-9][0-9]*)(?:&reply=[1-9][0-9]*)?\z~D',
                (string)$notice->link,
                $matches,
            )) {
                $rootsByNotice[$index] = (int)$matches[1];
            }
        }
        if ($rootsByNotice === []) {
            return $notifications;
        }

        $readable = array_flip(ThreadReplies::readableRootIds($userId, array_values(array_unique($rootsByNotice))));
        foreach ($rootsByNotice as $index => $rootId) {
            if (!isset($readable[$rootId])) {
                unset($notifications[$index]);
            } else {
                // Older versions copied the reply text into the inbox. The thread owns that content.
                $notifications[$index]->message = '';
            }
        }
        return array_values($notifications);
    }

    public function updateSidebarState() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $expanded = (int)($_POST['expanded'] ?? 0) === 1;
        $this->saveSidebarExpanded(Auth::user()->id, $expanded);

        $this->json(['success' => true, 'sidebar_expanded' => $expanded]);
    }

    public function markSeen() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $userId = Auth::user()->id;
        $rawIds = $_POST['ids'] ?? '';

        $incoming = [];
        if (is_array($rawIds)) {
            $incoming = $rawIds;
        } elseif (is_string($rawIds) && trim($rawIds) !== '') {
            $incoming = explode(',', $rawIds);
        }

        if (empty($incoming)) {
            $this->json(['success' => true, 'seen_ids' => $this->getSeenNotificationIds($userId)]);
        }

        $existingIds = $this->getSeenNotificationIds($userId);
        $mergedIds = array_merge($existingIds, $incoming);
        $savedIds = $this->saveSeenNotificationIds($userId, $mergedIds);

        $this->json(['success' => true, 'seen_ids' => $savedIds]);
    }

    public function markRead() {
        Auth::requireAuth();
        Auth::csrfValidate();
        $id = (int)($_POST['id'] ?? 0);

        if ($id <= 0) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.invalid_notification')], 400);
        }

        Database::query("UPDATE notifications SET `read` = 1 WHERE id = ? AND user_id = ?", [$id, Auth::user()->id]);
        $existingIds = $this->getSeenNotificationIds(Auth::user()->id);
        $this->saveSeenNotificationIds(Auth::user()->id, array_merge($existingIds, [$id]));
        $this->json(['success' => true]);
    }

    public function clearAll() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $userId = Auth::user()->id;
        $unreadIds = Database::query(
            "SELECT id FROM notifications WHERE user_id = ? AND `read` = 0",
            [$userId]
        )->fetchAll(PDO::FETCH_COLUMN);

        Database::query("UPDATE notifications SET `read` = 1 WHERE user_id = ? AND `read` = 0", [$userId]);

        if (!empty($unreadIds)) {
            $existingIds = $this->getSeenNotificationIds($userId);
            $this->saveSeenNotificationIds($userId, array_merge($existingIds, $unreadIds));
        }

        $this->json(['success' => true]);
    }
}
