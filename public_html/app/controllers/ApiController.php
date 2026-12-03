<?php
use Causette\Calls\CallSignals;
use Causette\Calls\CallTurnConfiguration;
use Causette\Http\ChatResponse;
use Causette\Localization\DisplayPreferences;
use Causette\Localization\Locale;
use Causette\Messaging\MessageSearch;
use Causette\Messaging\SavedMessages;
use Causette\Messaging\ThreadReplies;
use Causette\Security\ConversationRead;

require_once __DIR__ . '/../core/CallSignals.php';
require_once __DIR__ . '/../core/CallTurnConfiguration.php';
require_once __DIR__ . '/../core/ChatResponse.php';
require_once __DIR__ . '/../core/ConversationRead.php';
require_once __DIR__ . '/../core/DisplayPreferences.php';
require_once __DIR__ . '/../core/MessageSearch.php';
require_once __DIR__ . '/../core/SavedMessages.php';
require_once __DIR__ . '/../core/ThreadReplies.php';

class ApiController extends Controller {
    private const SIDEBAR_CUSTOM_MAX_CHATS = 8;
    private const SIDEBAR_CUSTOM_DEFAULT_LABEL = 'Custom';
    private const SIDEBAR_CUSTOM_MAX_LABEL_LENGTH = 10;

    private function getPinnedMessageSettingKey(int $chatId): string {
        return 'pinned_message_chat_' . $chatId;
    }

    private function getSidebarCustomSettingKey(int $userId): string {
        return 'chat_sidebar_custom_' . $userId;
    }

    private function getSidebarCustomLabelSettingKey(int $userId): string {
        return 'chat_sidebar_custom_label_' . $userId;
    }

    private function normalizeSidebarCustomLabel($incoming): string {
        $value = preg_replace('/\s+/u', ' ', trim((string)$incoming));
        if (!is_string($value) || $value === '') {
            return self::SIDEBAR_CUSTOM_DEFAULT_LABEL;
        }

        if (function_exists('mb_substr')) {
            $value = mb_substr($value, 0, self::SIDEBAR_CUSTOM_MAX_LABEL_LENGTH, 'UTF-8');
        } else {
            $value = substr($value, 0, self::SIDEBAR_CUSTOM_MAX_LABEL_LENGTH);
        }

        return $value === '' ? self::SIDEBAR_CUSTOM_DEFAULT_LABEL : $value;
    }

    private function normalizeSidebarCustomChatNumbers($incoming): array {
        if (!is_array($incoming)) {
            return [];
        }

        $normalized = [];
        $seen = [];

        foreach ($incoming as $value) {
            $raw = trim((string)$value);
            if ($raw === '' || !preg_match('/^\d+$/', $raw)) {
                continue;
            }

            $chatNumber = (string)((int)$raw);
            if ($chatNumber === '0' || isset($seen[$chatNumber])) {
                continue;
            }

            $seen[$chatNumber] = true;
            $normalized[] = $chatNumber;

            if (count($normalized) >= self::SIDEBAR_CUSTOM_MAX_CHATS) {
                break;
            }
        }

        return $normalized;
    }

    private function getAccessibleSidebarCustomChatNumbers(int $userId, array $chatNumbers): array {
        $normalized = $this->normalizeSidebarCustomChatNumbers($chatNumbers);
        if (empty($normalized)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($normalized), '?'));
        $params = array_merge([$userId], $normalized);

        $query = "SELECT c.chat_number
                  FROM chats c
                  JOIN chat_members cm ON cm.chat_id = c.id
                  WHERE cm.user_id = ?
                    AND c.chat_number IN ($placeholders)";

        if ($this->supportsChatSoftDelete()) {
            $query .= " AND c.deleted_at IS NULL";
        }

        $rows = Database::query($query, $params)->fetchAll();
        $allowed = [];
        foreach ($rows as $row) {
            $key = (string)((int)($row->chat_number ?? 0));
            if ($key !== '0') {
                $allowed[$key] = true;
            }
        }

        $result = [];
        foreach ($normalized as $chatNumber) {
            if (isset($allowed[$chatNumber])) {
                $result[] = $chatNumber;
            }
        }

        return array_slice($result, 0, self::SIDEBAR_CUSTOM_MAX_CHATS);
    }

    private function loadSidebarCustomChatNumbers(int $userId): array {
        $raw = Setting::get($this->getSidebarCustomSettingKey($userId));
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        return $this->normalizeSidebarCustomChatNumbers($decoded);
    }

    private function saveSidebarCustomChatNumbers(int $userId, array $chatNumbers): array {
        $sanitized = $this->getAccessibleSidebarCustomChatNumbers($userId, $chatNumbers);
        Setting::set($this->getSidebarCustomSettingKey($userId), json_encode($sanitized));
        return $sanitized;
    }

    private function loadSidebarCustomLabel(int $userId): string {
        $raw = Setting::get($this->getSidebarCustomLabelSettingKey($userId));
        return $this->normalizeSidebarCustomLabel($raw);
    }

    private function saveSidebarCustomLabelValue(int $userId, $label): string {
        $normalized = $this->normalizeSidebarCustomLabel($label);
        Setting::set($this->getSidebarCustomLabelSettingKey($userId), $normalized);
        return $normalized;
    }

    private function clearPinnedMessageForChat(int $chatId): void {
        Database::query("DELETE FROM settings WHERE `key` = ?", [$this->getPinnedMessageSettingKey($chatId)]);
    }

    private function getPinnedMessageForChat(int $chatId) {
        if ($chatId <= 0) {
            return null;
        }

        $rawPinnedMessageId = (string)(Setting::get($this->getPinnedMessageSettingKey($chatId)) ?? '');
        $pinnedMessageId = (int)$rawPinnedMessageId;
        if ($pinnedMessageId <= 0) {
            return null;
        }

        try {
            $message = Database::query(
                "SELECT m.id, m.chat_id, m.user_id, m.content, m.created_at, m.bot_name,
                        u.username, u.email AS user_email, u.user_number, u.avatar_filename
                 FROM messages m
                 JOIN users u ON u.id = m.user_id
                 WHERE m.id = ? AND m.chat_id = ?
                 LIMIT 1",
                [$pinnedMessageId, $chatId]
            )->fetch();
        } catch (Throwable $e) {
            if (stripos($e->getMessage(), 'avatar_filename') === false) {
                throw $e;
            }

            $message = Database::query(
                "SELECT m.id, m.chat_id, m.user_id, m.content, m.created_at, m.bot_name,
                        u.username, u.email AS user_email, u.user_number
                 FROM messages m
                 JOIN users u ON u.id = m.user_id
                 WHERE m.id = ? AND m.chat_id = ?
                 LIMIT 1",
                [$pinnedMessageId, $chatId]
            )->fetch();
        }

        if (!$message) {
            $this->clearPinnedMessageForChat($chatId);
            return null;
        }

        $message->username = User::decorateDeletedRetainedUsername($message->username ?? '', $message->user_email ?? null);

        $message->avatar_url = User::avatarUrl($message);
        $messages = [$message];
        Message::attachMentionMaps($messages);

        return ChatResponse::pinned($message);
    }

    private function supportsChatSoftDelete(): bool {
        return Chat::supportsSoftDelete();
    }

    private function chatIsSoftDeleted($chat): bool {
        return Chat::isSoftDeleted($chat);
    }

    private function supportsChatMemberMute(): bool {
        static $supports = null;
        if ($supports !== null) {
            return $supports;
        }

        $result = Database::query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_members' AND COLUMN_NAME = 'is_muted'"
        )->fetchColumn();

        $supports = ((int)$result) > 0;
        return $supports;
    }

    private function supportsChatMemberRole(): bool {
        static $supports = null;
        if ($supports !== null) {
            return $supports;
        }

        $result = Database::query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_members' AND COLUMN_NAME = 'role'"
        )->fetchColumn();

        $supports = ((int)$result) > 0;
        return $supports;
    }

    private function isGroupOwner($chatRow, int $userId): bool {
        if (!$chatRow || $userId <= 0) {
            return false;
        }

        return (int)($chatRow->created_by ?? 0) === $userId;
    }

    private function isGroupModerator(int $chatId, int $userId): bool {
        if (!$this->supportsChatMemberRole() || $chatId <= 0 || $userId <= 0) {
            return false;
        }

        $role = strtolower(trim((string)Database::query(
            "SELECT role FROM chat_members WHERE chat_id = ? AND user_id = ? LIMIT 1",
            [$chatId, $userId]
        )->fetchColumn()));

        return $role === 'moderator';
    }

    private function canPinGroupMessages($chatRow, int $chatId, int $userId): bool {
        if ($this->isGroupOwner($chatRow, $userId)) {
            return true;
        }

        return $this->isGroupModerator($chatId, $userId);
    }

    private function isGroupMemberMuted(int $chatId, int $userId): bool {
        if (!$this->supportsChatMemberMute() || $chatId <= 0 || $userId <= 0) {
            return false;
        }

        return (int)Database::query(
            "SELECT is_muted FROM chat_members WHERE chat_id = ? AND user_id = ? LIMIT 1",
            [$chatId, $userId]
        )->fetchColumn() === 1;
    }

    private function supportsLastSeenMessageId(): bool {
        static $supports = null;
        if ($supports !== null) {
            return $supports;
        }

        $result = Database::query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_members' AND COLUMN_NAME = 'last_seen_message_id'"
        )->fetchColumn();

        $supports = ((int)$result) > 0;
        return $supports;
    }

    private function supportsChatTitle(): bool {
        static $supports = null;
        if ($supports !== null) {
            return $supports;
        }

        $result = Database::query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chats' AND COLUMN_NAME = 'title'"
        )->fetchColumn();

        $supports = ((int)$result) > 0;
        return $supports;
    }

    private function supportsSystemEvents(): bool {
        static $supports = null;
        if ($supports !== null) {
            return $supports;
        }

        $result = Database::query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_system_events'"
        )->fetchColumn();

        $supports = ((int)$result) > 0;
        return $supports;
    }

    private function supportsPolls(): bool {
        return Chat::supportsPolls();
    }

    private function enrichActivePollPermissions($poll, $chatRow, int $chatId, int $userId, bool $isCurrentUserAdmin) {
        if (!$poll) {
            return null;
        }

        $canExpire = (int)($poll->creator_user_id ?? 0) === $userId
            || $this->isGroupOwner($chatRow, $userId)
            || $this->isGroupModerator($chatId, $userId)
            || $isCurrentUserAdmin;

        $poll->can_expire = $canExpire;
        return $poll;
    }

    public function searchPosts() {
        Auth::requireAuth();
        $userId = (int)Auth::user()->id;
        $q = trim($_GET['q'] ?? '');

        if ($q === '' || mb_strlen($q) < 2) {
            $this->json(['posts' => [], 'total' => 0, 'total_pages' => 0, 'page' => 1]);
        }

        if (mb_strlen($q) > 200) {
            $q = mb_substr($q, 0, 200);
        }

        $perPage = 10;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $search = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';

        $total = (int)Database::query(
            "SELECT COUNT(*)
             FROM posts p
             WHERE p.content LIKE ?",
            [$search]
        )->fetchColumn();

        $totalPages = max(1, (int)ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $statement = Database::getInstance()->prepare(
            "SELECT p.id AS post_id,
                    p.content,
                    p.created_at,
                    u.id AS author_id,
                    u.username AS author_username,
                    u.user_number AS author_user_number,
                    u.avatar_filename AS author_avatar_filename,
                    CASE WHEN f.id IS NOT NULL THEN 1 ELSE 0 END AS is_friend
             FROM posts p
             JOIN users u ON u.id = p.user_id
             LEFT JOIN friends f ON f.status = 'accepted'
                 AND ((f.user_id = ? AND f.friend_id = u.id) OR (f.friend_id = ? AND f.user_id = u.id))
             WHERE p.content LIKE ?
             ORDER BY p.created_at DESC, p.id DESC
             LIMIT ? OFFSET ?"
        );
        $statement->bindValue(1, $userId, PDO::PARAM_INT);
        $statement->bindValue(2, $userId, PDO::PARAM_INT);
        $statement->bindValue(3, $search, PDO::PARAM_STR);
        $statement->bindValue(4, $perPage, PDO::PARAM_INT);
        $statement->bindValue(5, $offset, PDO::PARAM_INT);
        $statement->execute();
        $results = $statement->fetchAll();

        foreach ($results as $r) {
            $r->author_user_number_formatted = User::formatUserNumber($r->author_user_number);
            $r->author_avatar_url = User::avatarUrl((object)[
                'avatar_filename' => $r->author_avatar_filename ?? null,
                'user_number' => $r->author_user_number ?? null
            ]);
            $r->is_friend = (bool)$r->is_friend;
        }

        $this->json(['posts' => $results, 'total' => $total, 'total_pages' => $totalPages, 'page' => $page]);
    }

    public function searchMessages() {
        Auth::requireAuth();
        $userId = (int)Auth::user()->id;
        $savedOnly = ($_GET['saved'] ?? null) === '1';
        $input = $_GET['q'] ?? '';
        $blank = is_string($input) && trim($input) === '';
        if (!$savedOnly && $blank) {
            $this->json(['messages' => [], 'total' => 0, 'total_pages' => 0, 'page' => 1]);
            return;
        }
        $search = $blank ? MessageSearch::savedOnly() : MessageSearch::parse($input, DisplayPreferences::timezone());
        if ($search === null) {
            $this->json(['error' => Locale::current()->text('ui.message_search_invalid')], 422);
            return;
        }

        $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $savedIds = $savedOnly ? SavedMessages::ids($userId) : null;
        $matched = $search->results($userId, $page, $this->supportsChatTitle(), $savedIds);
        $results = $matched['rows'];

        foreach ($results as $r) {
            $r->sender_username = User::decorateDeletedRetainedUsername($r->sender_username ?? '', $r->sender_email ?? null);
            $chatType = Chat::normalizeType($r->chat_type ?? null);
            $r->chat_number_formatted = User::formatUserNumber($r->chat_number);
            $r->chat_type_normalized = $chatType;

            if ($chatType === 'group') {
                $customTitle = trim((string)($r->chat_custom_title ?? ''));
                $r->chat_title = $customTitle !== '' ? $customTitle : $r->chat_number_formatted;
            } else {
                $customTitle = trim((string)($r->chat_custom_title ?? ''));
                $otherUsername = trim((string)($r->other_username ?? ''));
                if ($customTitle !== '') {
                    $r->chat_title = $customTitle;
                } else {
                    $r->chat_title = $otherUsername !== '' ? $otherUsername
                        : Locale::current()->text('ui.personal_chat_number', ['number' => $r->chat_number_formatted]);
                }
            }

            $r->sender_avatar_url = User::avatarUrl((object)[
                'avatar_filename' => $r->sender_avatar_filename ?? null,
                'user_number' => $r->sender_user_number ?? null
            ]);
        }

        $this->json(['messages' => ChatResponse::searchResults($results), 'total' => $matched['total'],
            'total_pages' => $matched['total_pages'], 'page' => $matched['page'], 'highlight_terms' => $search->terms()]);
    }

    public function setSavedMessage(): void
    {
        Auth::requireAuth();
        Auth::csrfValidate();
        $id = filter_var($_POST['message_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $saved = $_POST['saved'] ?? null;
        if ($id === false || !in_array($saved, ['0', '1'], true)) {
            $this->json(['error' => Locale::current()->text('ui.saved_messages_invalid')], 400);
            return;
        }
        $result = SavedMessages::update((int)Auth::user()->id, $id, $saved === '1');
        if ($result !== 'updated') {
            $label = $result === 'full' ? 'ui.saved_messages_limit' : 'ui.saved_message_unavailable';
            $this->json(['error' => Locale::current()->text($label, ['limit' => SavedMessages::LIMIT])], $result === 'full' ? 409 : 404);
            return;
        }
        $this->json(['saved' => $saved === '1']);
    }

    public function searchUsers() {
        Auth::requireAuth();
        $currentUserId = Auth::user()->id;
        $q = trim($_GET['q'] ?? '');
        if ($q === '') {
            $this->json(['users' => []]);
        }

        if (!preg_match('/^[A-Za-z0-9-]+$/', $q)) {
            $this->json([
                'error' => \Causette\Localization\Locale::current()->text('response.use_only_letters_numbers_and_dashes'),
                'users' => []
            ], 422);
        }

        $search = '%' . str_replace('-', '', $q) . '%';
        $results = Database::query("SELECT id, username, user_number, avatar_filename, presence_status, last_active_at FROM users WHERE id != ? AND (username LIKE ? OR user_number LIKE ?) LIMIT 10", [$currentUserId, '%' . $q . '%', $search])->fetchAll();

        foreach ($results as $r) {
            $r->formatted_user_number = User::formatUserNumber($r->user_number);
            $r->avatar_url = User::avatarUrl($r);
            User::attachEffectiveStatus($r);

            $r->friendship_status = null;
            $r->friendship_direction = null;
            $r->personal_chat_number = null;

            $friendship = Database::query(
                "SELECT user_id, friend_id, status
                 FROM friends
                 WHERE (user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?)
                 LIMIT 1",
                [$currentUserId, $r->id, $r->id, $currentUserId]
            )->fetch();

            if ($friendship) {
                $r->friendship_status = $friendship->status ?? null;
                $r->friendship_direction = ((int)$friendship->user_id === (int)$currentUserId) ? 'outgoing' : 'incoming';

                if (($r->friendship_status ?? null) === 'accepted') {
                    $chat = Chat::getOrCreatePersonalChat($currentUserId, $currentUserId, (int)$r->id);
                    if ($chat) {
                        $r->personal_chat_number = User::formatUserNumber($chat->chat_number);
                    }
                }
            }
        }

        $this->json(['users' => $results]);
    }

    public function getFriends() {
        Auth::requireAuth();
        $userId = Auth::user()->id;

        $friends = Database::query("SELECT u.id, u.username, u.user_number, u.avatar_filename, u.presence_status, u.last_active_at, u.created_at FROM friends f JOIN users u ON (CASE WHEN f.user_id = ? THEN f.friend_id ELSE f.user_id END) = u.id WHERE (f.user_id = ? OR f.friend_id = ?) AND f.status = 'accepted' ORDER BY u.username ASC", [$userId, $userId, $userId])->fetchAll();
        foreach ($friends as $friend) {
            $friend->formatted_user_number = User::formatUserNumber($friend->user_number);
            $friend->avatar_url = User::avatarUrl($friend);
            User::attachEffectiveStatus($friend);
        }

        $this->json(['friends' => $friends]);
    }

    public function getChats() {
        Auth::requireAuth();
        $userId = Auth::user()->id;
        $supportsLastSeen = $this->supportsLastSeenMessageId();
        $supportsChatTitle = $this->supportsChatTitle();
        $supportsManualUnread = (bool)Database::query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_members' AND COLUMN_NAME = 'manually_unread'"
        )->fetchColumn();

        $favoriteRows = Database::query(
            "SELECT favorite_user_id FROM friend_favorites WHERE user_id = ?",
            [$userId]
        )->fetchAll();
        $favoriteUserIds = [];
        foreach ($favoriteRows as $favoriteRow) {
            $favoriteUserIds[(int)$favoriteRow->favorite_user_id] = true;
        }

        $query = "SELECT c.id,
                         c.chat_number,
                         c.type,
                 " . ($supportsChatTitle ? "c.title AS custom_title," : "NULL AS custom_title,") . "
                         c.created_at,
                 " . ($supportsManualUnread ? 'cm.manually_unread,' : '0 AS manually_unread,') . "
                         (SELECT m.content FROM messages m WHERE m.chat_id = c.id ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_message,
                         (SELECT m.created_at FROM messages m WHERE m.chat_id = c.id ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_message_at,
                         (SELECT m.user_id FROM messages m WHERE m.chat_id = c.id ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_message_user_id,
                         (SELECT m.bot_name FROM messages m WHERE m.chat_id = c.id ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_message_bot_name,
                         (SELECT u.username FROM messages m JOIN users u ON u.id = m.user_id WHERE m.chat_id = c.id ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_message_sender_username,
                         (SELECT u.email FROM messages m JOIN users u ON u.id = m.user_id WHERE m.chat_id = c.id ORDER BY m.created_at DESC, m.id DESC LIMIT 1) AS last_message_sender_email,";

        if ($supportsLastSeen) {
            $query .= "
                         (SELECT COUNT(*)
                          FROM messages mu
                          WHERE mu.chat_id = c.id
                                                        AND mu.user_id != cm.user_id
                            AND mu.id > COALESCE(cm.last_seen_message_id, 0)) AS unread_count,";
        } else {
            $query .= "
                         0 AS unread_count,";
        }

        $query .= "
                         (SELECT u.id
                          FROM chat_members cm2
                          JOIN users u ON u.id = cm2.user_id
                          WHERE cm2.chat_id = c.id AND cm2.user_id != ?
                          ORDER BY cm2.joined_at ASC
                          LIMIT 1) AS other_user_id,
                         (SELECT u.username
                          FROM chat_members cm2
                          JOIN users u ON u.id = cm2.user_id
                          WHERE cm2.chat_id = c.id AND cm2.user_id != ?
                          ORDER BY cm2.joined_at ASC
                          LIMIT 1) AS other_username,
                         (SELECT u.presence_status
                          FROM chat_members cm2
                          JOIN users u ON u.id = cm2.user_id
                          WHERE cm2.chat_id = c.id AND cm2.user_id != ?
                          ORDER BY cm2.joined_at ASC
                          LIMIT 1) AS other_presence_status,
                         (SELECT u.last_active_at
                          FROM chat_members cm2
                          JOIN users u ON u.id = cm2.user_id
                          WHERE cm2.chat_id = c.id AND cm2.user_id != ?
                          ORDER BY cm2.joined_at ASC
                                  LIMIT 1) AS other_last_active_at,
                                 (SELECT COUNT(DISTINCT cp.user_id)
                                  FROM calls c_active
                                  JOIN call_participants cp ON cp.call_id = c_active.id
                                  WHERE c_active.chat_id = c.id
                                     AND c_active.status = 'active'
                                     AND cp.left_at IS NULL) AS active_call_participant_count
                  FROM chats c
                  JOIN chat_members cm ON cm.chat_id = c.id
                  WHERE cm.user_id = ?";

        if ($this->supportsChatSoftDelete()) {
            $query .= "
                    AND c.deleted_at IS NULL";
        }

        $query .= "
                  ORDER BY COALESCE(last_message_at, c.created_at) DESC";

        $chats = Database::query(
            $query,
            [$userId, $userId, $userId, $userId, $userId]
        )->fetchAll();

        foreach ($chats as $chat) {
            $chat->type = Chat::normalizeType($chat->type ?? null);
            $chat->last_message_sender_username = User::decorateDeletedRetainedUsername(
                $chat->last_message_sender_username ?? '',
                $chat->last_message_sender_email ?? null
            );
            $chat->is_favorite = false;
            $chat->unread_count = max(0, (int)($chat->unread_count ?? 0));
            $chat->manually_unread = (bool)($chat->manually_unread ?? false);
            $chat->active_call_participant_count = max(0, (int)($chat->active_call_participant_count ?? 0));
            $chat->chat_number_formatted = User::formatUserNumber($chat->chat_number);
            $chat->has_custom_title = false;
            if ($chat->type === 'group') {
                $customTitle = trim((string)($chat->custom_title ?? ''));
                if ($customTitle !== '') {
                    $chat->chat_title = $customTitle;
                    $chat->has_custom_title = true;
                } else {
                    $chat->chat_title = $chat->chat_number_formatted;
                }
                continue;
            }

            $chat->effective_status = 'offline';
            $chat->effective_status_label = 'Offline';
            $chat->effective_status_text_class = 'text-red-400';
            $chat->effective_status_dot_class = 'bg-red-500';

            if ((int)($chat->other_user_id ?? 0) > 0) {
                $otherUser = (object)[
                    'id' => (int)$chat->other_user_id,
                    'presence_status' => $chat->other_presence_status ?? null,
                    'last_active_at' => $chat->other_last_active_at ?? null
                ];
                User::attachEffectiveStatus($otherUser);

                $chat->is_favorite = isset($favoriteUserIds[(int)$otherUser->id]);

                $chat->effective_status = $otherUser->effective_status;
                $chat->effective_status_label = $otherUser->effective_status_label;
                $chat->effective_status_text_class = $otherUser->effective_status_text_class;
                $chat->effective_status_dot_class = $otherUser->effective_status_dot_class;
            }

            $customTitle = trim((string)($chat->custom_title ?? ''));
            if ($customTitle !== '') {
                $chat->chat_title = $customTitle;
            } elseif (!empty($chat->other_username)) {
                $chat->chat_title = $chat->other_username;
            } else {
                $chat->chat_title = Locale::current()->text('ui.personal_chat_number', ['number' => $chat->chat_number_formatted]);
            }
        }

        $this->json(['chats' => ChatResponse::conversations($chats)]);
    }

    public function getSidebarCustomChats() {
        Auth::requireAuth();

        $userId = (int)Auth::user()->id;
        $existing = $this->loadSidebarCustomChatNumbers($userId);
        $sanitized = $this->getAccessibleSidebarCustomChatNumbers($userId, $existing);

        if (count($existing) !== count($sanitized) || implode(',', $existing) !== implode(',', $sanitized)) {
            Setting::set($this->getSidebarCustomSettingKey($userId), json_encode($sanitized));
        }

        $this->json(['chat_numbers' => $sanitized]);
    }

    public function getSidebarCustomLabel() {
        Auth::requireAuth();

        $userId = (int)Auth::user()->id;
        $label = $this->loadSidebarCustomLabel($userId);

        $this->json(['custom_label' => $label]);
    }

    public function saveSidebarCustomChats() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $userId = (int)Auth::user()->id;
        $raw = $_POST['chat_numbers'] ?? '[]';

        $incoming = [];
        if (is_array($raw)) {
            $incoming = $raw;
        } elseif (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $incoming = $decoded;
            }
        }

        $saved = $this->saveSidebarCustomChatNumbers($userId, $incoming);
        $this->json(['success' => true, 'chat_numbers' => $saved]);
    }

    public function saveSidebarCustomLabel() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $userId = (int)Auth::user()->id;
        $label = $_POST['label'] ?? '';
        $saved = $this->saveSidebarCustomLabelValue($userId, $label);

        $this->json(['success' => true, 'custom_label' => $saved]);
    }

    public function getMessages($params) {
        Auth::requireAuth();
        $chatId = (int)($params['chat_id'] ?? 0);
        $authUser = Auth::user();
        $userId = $authUser->id;
        $isCurrentUserAdmin = strtolower(trim((string)($authUser->role ?? 'user'))) === 'admin';
        $supportsLastSeen = $this->supportsLastSeenMessageId();

        $chatRow = null;
        if ($this->supportsChatSoftDelete()) {
            $chatRow = Database::query("SELECT id, type, non_member_visibility, deleted_at FROM chats WHERE id = ?", [$chatId])->fetch();
            if (!$chatRow || $this->chatIsSoftDeleted($chatRow)) {
                $this->json(['error' => \Causette\Localization\Locale::current()->text('response.chat_not_found')], 404);
            }
        }
        if (!$chatRow) {
            $chatRow = Database::query("SELECT id, type, non_member_visibility FROM chats WHERE id = ?", [$chatId])->fetch();
        }

        $allowed = Database::query("SELECT id FROM chat_members WHERE chat_id = ? AND user_id = ?", [$chatId, $userId])->fetch();
        if (!ConversationRead::allows($chatRow ?: null, (bool)$allowed)) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.access_denied')], 403);
        }
        $isPublicGroupViewer = !$allowed;

        Attachment::cleanupExpiredForChat($chatId);

        try {
            $messages = Database::query(
                "SELECT m.id, m.chat_id, m.user_id, m.content, m.created_at, m.edited_at,
                        m.quoted_message_id, m.quoted_user_id, m.quoted_content, m.bot_name,
                        u.username, u.email AS user_email, u.user_number, u.avatar_filename, u.presence_status, u.last_active_at,
                        qu.username AS quoted_username, qu.user_number AS quoted_user_number, qm.bot_name AS quoted_bot_name
                 FROM messages m
                 JOIN users u ON u.id = m.user_id
                 LEFT JOIN users qu ON qu.id = m.quoted_user_id
                 LEFT JOIN messages qm ON qm.id = m.quoted_message_id AND qm.chat_id = m.chat_id
                 WHERE m.chat_id = ?
                 ORDER BY m.created_at DESC, m.id DESC
                 LIMIT 200",
                [$chatId]
            )->fetchAll();
        } catch (Throwable $e) {
            if (stripos($e->getMessage(), 'avatar_filename') === false && stripos($e->getMessage(), 'edited_at') === false) {
                throw $e;
            }

            $messages = Database::query(
                "SELECT m.id, m.chat_id, m.user_id, m.content, m.created_at,
                        m.quoted_message_id, m.quoted_user_id, m.quoted_content, m.bot_name,
                        u.username, u.email AS user_email, u.user_number, u.presence_status, u.last_active_at,
                        qu.username AS quoted_username, qu.user_number AS quoted_user_number, qm.bot_name AS quoted_bot_name
                 FROM messages m
                 JOIN users u ON u.id = m.user_id
                 LEFT JOIN users qu ON qu.id = m.quoted_user_id
                 LEFT JOIN messages qm ON qm.id = m.quoted_message_id AND qm.chat_id = m.chat_id
                 WHERE m.chat_id = ?
                 ORDER BY m.created_at DESC, m.id DESC
                 LIMIT 200",
                [$chatId]
            )->fetchAll();
        }

        // Query newest-first for windowing, then restore chronological order for rendering.
        $messages = array_reverse($messages);

        $latestMessageId = !empty($messages) ? (int)($messages[count($messages) - 1]->id ?? 0) : 0;

        foreach ($messages as $message) {
            if (!empty($message->bot_name)) {
                $message->username = $message->bot_name;
            } else {
                $message->username = User::decorateDeletedRetainedUsername($message->username ?? '', $message->user_email ?? null);
            }
            $message->avatar_url = User::avatarUrl($message);
        }
        User::attachMessageAuthorStatuses($messages);
        Message::attachMentionMaps($messages);
        Message::attachQuoteMentionMaps($messages);
        Message::attachReactions($messages, (int)$userId);
        Attachment::attachSubmittedToMessages($messages);
        if ($allowed) {
            ThreadReplies::attachCounts($messages);
        }

        $isGroupChat = Chat::isGroupType($chatRow->type ?? null);
        $groupEditWindow = 'never';
        $groupDeleteWindow = 'never';
        if ($isGroupChat) {
            $groupEditWindow = (string)(Setting::get('group_edit_window_' . $chatId) ?? 'never');
            $groupDeleteWindow = (string)(Setting::get('group_delete_window_' . $chatId) ?? 'never');
        }

        $quotedIds = Database::query(
            "SELECT DISTINCT quoted_message_id FROM messages WHERE chat_id = ? AND quoted_message_id IS NOT NULL",
            [$chatId]
        )->fetchAll(PDO::FETCH_COLUMN);
        $quotedIdSet = array_flip($quotedIds ?: []);
        foreach ($messages as $msg) {
            if (!($msg->is_system_event ?? false)) {
                $msg->is_quoted = isset($quotedIdSet[(int)$msg->id]);
                $msg->has_attachments = !empty($msg->attachments) && is_array($msg->attachments) && count($msg->attachments) > 0;
            }
        }

        if ($this->supportsSystemEvents()) {
            $systemEvents = Database::query(
                "SELECT id, chat_id, event_type, content, created_at, 1 AS is_system_event
                 FROM chat_system_events WHERE chat_id = ? ORDER BY created_at DESC, id DESC LIMIT 200",
                [$chatId]
            )->fetchAll();

            $combined = array_merge($messages, $systemEvents);
            usort($combined, function ($a, $b) {
                $timeCmp = strcmp((string)($a->created_at ?? ''), (string)($b->created_at ?? ''));
                if ($timeCmp !== 0) {
                    return $timeCmp;
                }

                $aIsSystem = !empty($a->is_system_event) ? 1 : 0;
                $bIsSystem = !empty($b->is_system_event) ? 1 : 0;
                if ($aIsSystem !== $bIsSystem) {
                    return $aIsSystem <=> $bIsSystem;
                }

                return ((int)($a->id ?? 0)) <=> ((int)($b->id ?? 0));
            });
            $messages = array_values(array_slice($combined, -200));
        }

        $typingUsers = [];
        if ($allowed) {
            try {
                $typingUsers = Database::query(
                    "SELECT u.id, u.username, u.avatar_filename
                     FROM chat_typing_status cts
                     JOIN users u ON u.id = cts.user_id
                     WHERE cts.chat_id = ?
                       AND cts.user_id != ?
                       AND cts.updated_at >= NOW() - INTERVAL 8 SECOND
                     ORDER BY cts.updated_at DESC",
                    [$chatId, $userId]
                )->fetchAll();
            } catch (Throwable $e) {
                $message = $e->getMessage();
                if (stripos($message, 'chat_typing_status') === false && stripos($message, 'avatar_filename') === false) {
                    throw $e;
                }

                $typingUsers = [];
            }
        }
        foreach ($typingUsers as $typingUser) {
            $typingUser->avatar_url = User::avatarUrl($typingUser);
        }

        if ($supportsLastSeen && $allowed) {
            if ($latestMessageId > 0) {
                Database::query(
                    "UPDATE chat_members
                     SET last_seen_message_id = CASE
                         WHEN last_seen_message_id IS NULL OR last_seen_message_id < ? THEN ?
                         ELSE last_seen_message_id
                     END
                     WHERE chat_id = ? AND user_id = ?",
                    [$latestMessageId, $latestMessageId, $chatId, $userId]
                );
            }
        }

        $pinnedMessage = $this->getPinnedMessageForChat($chatId);

        $activePoll = null;
        if ($isGroupChat && $this->supportsPolls()) {
            $activePoll = Chat::getActivePollForChat($chatId, (int)$userId);
            $activePoll = $this->enrichActivePollPermissions($activePoll, $chatRow, $chatId, (int)$userId, $isCurrentUserAdmin);
        }

        $timeline = ChatResponse::messages($messages);
        $revision = hash('sha256', json_encode($timeline, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        $response = [
            'timeline_revision' => $revision,
            'typing_users' => $typingUsers,
            'pinned_message' => $pinnedMessage,
            'active_poll' => $activePoll,
        ];
        if (($_SERVER['HTTP_X_CAUSETTE_TIMELINE'] ?? '') !== $revision) {
            $response['messages'] = $timeline;
        }
        if ($isGroupChat) {
            $response['group_edit_window'] = $groupEditWindow;
            $response['group_delete_window'] = $groupDeleteWindow;
            $response['is_group_public_viewer'] = $isPublicGroupViewer;
        }

        if ($isGroupChat) {
            if ($allowed) {
                $isMuted = $this->isGroupMemberMuted($chatId, (int)$userId);
                $response['can_send_message'] = !$isMuted;
                $response['can_send_message_reason'] = $isMuted ? 'group_muted' : '';
            } else {
                $response['can_send_message'] = false;
                $response['can_send_message_reason'] = 'group_read_only_public';
            }
        }

        $this->json($response);
    }

    public function pinMessage() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $chatId = (int)($_POST['chat_id'] ?? 0);
        $messageId = (int)($_POST['message_id'] ?? 0);
        $forceReplace = (int)($_POST['force_replace'] ?? 0) === 1;
        $userId = (int)Auth::user()->id;

        if ($chatId <= 0 || $messageId <= 0) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.invalid_payload')], 400);
        }

        $member = Database::query("SELECT id FROM chat_members WHERE chat_id = ? AND user_id = ?", [$chatId, $userId])->fetch();
        if (!$member) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.access_denied')], 403);
        }

        $chat = null;
        if ($this->supportsChatSoftDelete()) {
            $chat = Database::query("SELECT id, type, created_by, deleted_at FROM chats WHERE id = ?", [$chatId])->fetch();
            if (!$chat || $this->chatIsSoftDeleted($chat)) {
                $this->json(['error' => \Causette\Localization\Locale::current()->text('response.chat_not_found')], 404);
            }
        }
        if (!$chat) {
            $chat = Database::query("SELECT id, type, created_by FROM chats WHERE id = ?", [$chatId])->fetch();
            if (!$chat) {
                $this->json(['error' => \Causette\Localization\Locale::current()->text('response.chat_not_found')], 404);
            }
        }

        if (Chat::isGroupType($chat->type ?? null) && !$this->canPinGroupMessages($chat, $chatId, $userId)) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.only_group_owners_or_moderators_can_pin_messages')], 403);
        }

        $message = Database::query(
            "SELECT id FROM messages WHERE id = ? AND chat_id = ? LIMIT 1",
            [$messageId, $chatId]
        )->fetch();
        if (!$message) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.message_not_found')], 404);
        }

        $settingKey = $this->getPinnedMessageSettingKey($chatId);
        $currentPinnedMessageId = (int)((string)(Setting::get($settingKey) ?? '0'));
        if ($currentPinnedMessageId > 0 && $currentPinnedMessageId !== $messageId && !$forceReplace) {
            $this->json([
                'success' => false,
                'requires_confirm' => true,
                'pinned_message' => $this->getPinnedMessageForChat($chatId)
            ], 409);
        }

        Setting::set($settingKey, (string)$messageId);

        $this->json([
            'success' => true,
            'replaced' => $currentPinnedMessageId > 0 && $currentPinnedMessageId !== $messageId,
            'pinned_message' => $this->getPinnedMessageForChat($chatId)
        ]);
    }

    public function unpinMessage() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $chatId = (int)($_POST['chat_id'] ?? 0);
        $userId = (int)Auth::user()->id;

        if ($chatId <= 0) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.invalid_payload')], 400);
        }

        $member = Database::query("SELECT id FROM chat_members WHERE chat_id = ? AND user_id = ?", [$chatId, $userId])->fetch();
        if (!$member) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.access_denied')], 403);
        }

        $chat = null;
        if ($this->supportsChatSoftDelete()) {
            $chat = Database::query("SELECT id, type, created_by, deleted_at FROM chats WHERE id = ?", [$chatId])->fetch();
            if (!$chat || $this->chatIsSoftDeleted($chat)) {
                $this->json(['error' => \Causette\Localization\Locale::current()->text('response.chat_not_found')], 404);
            }
        }
        if (!$chat) {
            $chat = Database::query("SELECT id, type, created_by FROM chats WHERE id = ?", [$chatId])->fetch();
            if (!$chat) {
                $this->json(['error' => \Causette\Localization\Locale::current()->text('response.chat_not_found')], 404);
            }
        }

        if (Chat::isGroupType($chat->type ?? null) && !$this->canPinGroupMessages($chat, $chatId, $userId)) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.only_group_owners_or_moderators_can_unpin_messages')], 403);
        }

        $this->clearPinnedMessageForChat($chatId);

        $this->json([
            'success' => true,
            'pinned_message' => null
        ]);
    }

    public function updateTyping() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $chatId = (int)($_POST['chat_id'] ?? 0);
        $isTyping = (int)($_POST['is_typing'] ?? 0) === 1;
        $userId = Auth::user()->id;

        if ($chatId <= 0) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.invalid_payload')], 400);
        }

        $allowed = Database::query("SELECT id FROM chat_members WHERE chat_id = ? AND user_id = ?", [$chatId, $userId])->fetch();
        if (!$allowed) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.access_denied')], 403);
        }

        try {
            if ($isTyping) {
                Database::query(
                    "INSERT INTO chat_typing_status (chat_id, user_id) VALUES (?, ?)
                     ON DUPLICATE KEY UPDATE updated_at = CURRENT_TIMESTAMP",
                    [$chatId, $userId]
                );
            } else {
                Database::query("DELETE FROM chat_typing_status WHERE chat_id = ? AND user_id = ?", [$chatId, $userId]);
            }
        } catch (Throwable $e) {
            if (stripos($e->getMessage(), 'chat_typing_status') === false) {
                throw $e;
            }
        }

        $this->json(['success' => true]);
    }

    public function getNotifications() {
        Auth::requireAuth();
        $userId = Auth::user()->id;
        $notifs = Database::query("SELECT id, type, title, message, link, `read`, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 50", [$userId])->fetchAll();
        $this->json(['notifications' => $notifs]);
    }

    public function getInvites() {
        Auth::requireAuth();
        $invites = Database::query("SELECT ic.code, ic.used_by, u.username AS used_by_username, ic.used_at, ic.created_at FROM invite_codes ic LEFT JOIN users u ON u.id = ic.used_by WHERE ic.creator_id = ? ORDER BY ic.created_at DESC", [Auth::user()->id])->fetchAll();
        $this->json(['invites' => $invites]);
    }

    public function getActiveCall($params) {
        Auth::requireAuth();
        $chatId = (int)($params['chat_id'] ?? 0);

        $allowed = Database::query("SELECT id FROM chat_members WHERE chat_id = ? AND user_id = ?", [$chatId, Auth::user()->id])->fetch();
        if (!$allowed) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.access_denied')], 403);
        }

                $call = Database::query(
                        "SELECT c.id,
                                        c.chat_id,
                                        c.started_by,
                                        u.username AS started_by_username,
                                        c.status,
                                        c.started_at,
                                        (SELECT COUNT(DISTINCT cp.user_id)
                                         FROM call_participants cp
                                         WHERE cp.call_id = c.id
                                             AND cp.left_at IS NULL) AS participant_count,
                                        (SELECT GROUP_CONCAT(DISTINCT cp_list.user_id ORDER BY cp_list.user_id SEPARATOR ',')
                                         FROM call_participants cp_list
                                         WHERE cp_list.call_id = c.id
                                             AND cp_list.left_at IS NULL) AS participant_user_ids,
                                        (SELECT COUNT(*)
                                         FROM call_participants cp_self
                                         WHERE cp_self.call_id = c.id
                                             AND cp_self.user_id = ?
                                             AND cp_self.left_at IS NULL) AS current_user_joined
                         FROM calls c
                         JOIN users u ON u.id = c.started_by
                         WHERE c.chat_id = ?
                             AND c.status = 'active'
                         ORDER BY c.started_at DESC
                         LIMIT 1",
                        [Auth::user()->id, $chatId]
                )->fetch();
        $this->json(['call' => $call ?: null]);
    }

        public function getCurrentActiveCall() {
                Auth::requireAuth();
                $userId = (int)Auth::user()->id;

                $call = Database::query(
                        "SELECT c.id,
                                        c.chat_id,
                                        c.started_by,
                            u.username AS started_by_username,
                                        c.status,
                                        c.started_at,
                                        ch.chat_number,
                                        ch.type AS chat_type,
                                        (SELECT COUNT(DISTINCT cp.user_id)
                                         FROM call_participants cp
                                         WHERE cp.call_id = c.id
                                             AND cp.left_at IS NULL) AS participant_count,
                                        (SELECT GROUP_CONCAT(DISTINCT cp_list.user_id ORDER BY cp_list.user_id SEPARATOR ',')
                                         FROM call_participants cp_list
                                         WHERE cp_list.call_id = c.id
                                             AND cp_list.left_at IS NULL) AS participant_user_ids,
                                        (SELECT COUNT(*)
                                         FROM call_participants cp_self
                                         WHERE cp_self.call_id = c.id
                                             AND cp_self.user_id = ?
                                             AND cp_self.left_at IS NULL) AS current_user_joined
                         FROM calls c
                         JOIN chats ch ON ch.id = c.chat_id
                         JOIN users u ON u.id = c.started_by
                         WHERE c.status = 'active'
                             AND (
                                 LOWER(TRIM(ch.type)) != 'group'
                                 OR EXISTS (
                                     SELECT 1
                                     FROM call_participants cp_self_active
                                     WHERE cp_self_active.call_id = c.id
                                       AND cp_self_active.user_id = ?
                                       AND cp_self_active.left_at IS NULL
                                 )
                             )
                             AND EXISTS (
                                     SELECT 1
                                     FROM chat_members cm
                                     WHERE cm.chat_id = c.chat_id
                                         AND cm.user_id = ?
                             )
                         ORDER BY current_user_joined DESC, c.started_at DESC
                         LIMIT 1",
                        [$userId, $userId, $userId]
                )->fetch();

                    $excludeCallId = (int)($call->id ?? 0);
                    $incomingCall = Database::query(
                        "SELECT c.id,
                                c.chat_id,
                                c.started_by,
                                u.username AS started_by_username,
                                c.status,
                                c.started_at,
                                ch.chat_number,
                                ch.type AS chat_type,
                                (SELECT COUNT(DISTINCT cp.user_id)
                                 FROM call_participants cp
                                 WHERE cp.call_id = c.id
                                     AND cp.left_at IS NULL) AS participant_count,
                                (SELECT GROUP_CONCAT(DISTINCT cp_list.user_id ORDER BY cp_list.user_id SEPARATOR ',')
                                 FROM call_participants cp_list
                                 WHERE cp_list.call_id = c.id
                                     AND cp_list.left_at IS NULL) AS participant_user_ids,
                                (SELECT COUNT(*)
                                 FROM call_participants cp_self
                                 WHERE cp_self.call_id = c.id
                                     AND cp_self.user_id = ?
                                     AND cp_self.left_at IS NULL) AS current_user_joined
                         FROM calls c
                         JOIN chats ch ON ch.id = c.chat_id
                         JOIN users u ON u.id = c.started_by
                         WHERE c.status = 'active'
                             AND LOWER(TRIM(ch.type)) != 'group'
                             AND c.started_by != ?
                             AND (? <= 0 OR c.id != ?)
                             AND EXISTS (
                                 SELECT 1
                                 FROM chat_members cm
                                 WHERE cm.chat_id = c.chat_id
                                 AND cm.user_id = ?
                             )
                             AND NOT EXISTS (
                                 SELECT 1
                                 FROM call_participants cp_self_active
                                 WHERE cp_self_active.call_id = c.id
                                 AND cp_self_active.user_id = ?
                                 AND cp_self_active.left_at IS NULL
                             )
                         ORDER BY c.started_at DESC
                         LIMIT 1",
                        [$userId, $userId, $excludeCallId, $excludeCallId, $userId, $userId]
                    )->fetch();

                    $this->json(['call' => $call ?: null, 'incoming_call' => $incomingCall ?: null]);
        }

    public function getCallSignal($params) {
        Auth::requireAuth();

        $callId = CallSignals::id($params['call_id'] ?? null, 1);
        $userId = (int) Auth::user()->id;
        $sinceId = CallSignals::id($_GET['since_id'] ?? 0, 0, CallSignals::MAX_CURSOR);
        $locale = \Causette\Localization\Locale::current();
        if ($callId === null || $sinceId === null) {
            $this->json(['error' => $locale->text('calls.invalid_signal_cursor')], 400);
            return;
        }

        $call = Database::query("SELECT id, chat_id FROM calls WHERE id = ? AND status = 'active'", [$callId])->fetch();
        if (!$call) {
            $this->json(['error' => $locale->text('calls.call_not_found')], 404);
            return;
        }

        $viewer = CallSignals::participant($callId, (int) $call->chat_id, $userId);
        if (!$viewer) {
            $this->json(['error' => $locale->text('calls.access_denied')], 403);
            return;
        }

        $participants = Database::query(
            'SELECT cp.user_id,
                    MAX(cp.screen_sharing) AS screen_sharing,
                    MAX(cp.joined_at) AS joined_at,
                    u.username
             FROM call_participants cp
             JOIN chat_members cm ON cm.chat_id = ? AND cm.user_id = cp.user_id
             JOIN users u ON u.id = cp.user_id AND COALESCE(u.is_banned, 0) = 0
             WHERE cp.call_id = ? AND cp.user_id != ? AND cp.left_at IS NULL
             GROUP BY cp.user_id, u.username
             ORDER BY joined_at, cp.user_id
             LIMIT 99',
            [(int) $call->chat_id, $callId, $userId],
        )->fetchAll();

        $signals = CallSignals::page($callId, (int) $call->chat_id, $userId, $sinceId, (string) $viewer->joined_at);

        $nextSinceId = $sinceId;
        $normalizedSignals = [];
        foreach ($signals as $signal) {
            $id = (int)($signal->id ?? 0);
            if ($id > $nextSinceId) {
                $nextSinceId = $id;
            }

            $normalizedSignals[] = [
                'id' => $id,
                'from_user_id' => (int)($signal->from_user_id ?? 0),
                'type' => (string)($signal->signal_type ?? ''),
                'payload' => (string)($signal->payload ?? ''),
                'created_at' => $signal->created_at ?? null,
            ];
        }

        $normalizedParticipants = array_map(static function ($participant) {
            return [
                'user_id' => (int)($participant->user_id ?? 0),
                'username' => (string)($participant->username ?? ''),
                'screen_sharing' => (bool)($participant->screen_sharing ?? false),
                'joined_at' => $participant->joined_at ?? null,
            ];
        }, $participants ?: []);

        $legacyPeer = null;
        foreach ($normalizedParticipants as $participant) {
            if ((int)($participant['user_id'] ?? 0) > 0) {
                $legacyPeer = [
                    'offer' => null,
                    'answer' => null,
                    'ice_candidates' => [],
                    'screen_sharing' => (bool)($participant['screen_sharing'] ?? false),
                    'username' => $participant['username'] ?? null,
                ];
                break;
            }
        }

        $response = [
            'peer' => $legacyPeer ?: [
                'offer' => null,
                'answer' => null,
                'ice_candidates' => [],
                'screen_sharing' => false,
                'username' => null,
            ],
            'participants' => $normalizedParticipants,
            'signals' => $normalizedSignals,
            'next_since_id' => $nextSinceId,
        ];
        if (($_GET['refresh_ice'] ?? null) === '1') {
            header('Cache-Control: private, no-store');
            $response['turn'] = CallTurnConfiguration::issueFor($callId, $userId);
        }
        $this->json($response);
    }

    public function getServers() {
        Auth::requireAuth();
        $servers = Database::query("SELECT s.id, s.server_number, s.name, s.created_at FROM servers s JOIN server_members sm ON sm.server_id = s.id WHERE sm.user_id = ? ORDER BY s.name ASC", [Auth::user()->id])->fetchAll();
        $this->json(['servers' => $servers, 'coming_soon' => true]);
    }

    public function getChannels($params) {
        Auth::requireAuth();
        $serverId = (int)($params['server_id'] ?? 0);

        $allowed = Database::query("SELECT id FROM server_members WHERE server_id = ? AND user_id = ?", [$serverId, Auth::user()->id])->fetch();
        if (!$allowed) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.access_denied')], 403);
        }

        $channels = Database::query("SELECT id, channel_number, name, type, created_at FROM channels WHERE server_id = ? ORDER BY name ASC", [$serverId])->fetchAll();
        $this->json(['channels' => $channels, 'coming_soon' => true]);
    }

    public function updateStatus() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $status = User::normalizePresenceStatus($_POST['status'] ?? null);
        if ($status === null || $status === 'paused') {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.invalid_status')], 400);
        }

        $userId = (int)Auth::user()->id;
        User::setPresenceStatus($userId, $status);

        $user = User::find($userId);
        User::attachEffectiveStatus($user);

        $this->json([
            'success' => true,
            'selected_status' => $status,
            'effective_status' => $user->effective_status,
            'effective_status_label' => $user->effective_status_label,
            'effective_status_text_class' => $user->effective_status_text_class,
            'effective_status_dot_class' => $user->effective_status_dot_class
        ]);
    }
}
