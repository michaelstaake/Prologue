<?php
use Causette\Chat\GroupHistoryText;
use Causette\Chat\PollDraft;
use Causette\Localization\DisplayPreferences;
use Causette\Localization\Locale;
use Causette\Messaging\ConversationNotifications;
use Causette\Messaging\SavedMessages;
use Causette\Storage\AttachmentBudget;
use Causette\View\HtmlJson;

require_once __DIR__ . '/../core/HtmlJson.php';
require_once __DIR__ . '/../core/ContentSecurityPolicy.php';
require_once __DIR__ . '/../core/Locale.php';
require_once __DIR__ . '/../core/CallHistoryText.php';
require_once __DIR__ . '/../core/GroupHistoryText.php';
require_once __DIR__ . '/../core/DisplayPreferences.php';
require_once __DIR__ . '/../core/PollDraft.php';
require_once __DIR__ . '/../core/ReactionCatalog.php';
require_once __DIR__ . '/../core/SavedMessages.php';
require_once __DIR__ . '/../core/ConversationNotifications.php';

$chatLocale = Locale::current();
$showImageThumbnails = DisplayPreferences::effective()['image_preview'] !== 'collapsed';
$tr = $chatLocale->html(...);
$chatLabel = static fn(string $key): string => $chatLocale->html('chat.' . $key);

$emojiDirs = [];
if (defined('STORAGE_FILESYSTEM_ROOT')) {
    $configuredStorageRoot = trim((string)STORAGE_FILESYSTEM_ROOT);
    if ($configuredStorageRoot !== '') {
        $emojiDirs[] = rtrim($configuredStorageRoot, '/') . '/emojis';
    }
}
$emojiDirs[] = dirname(__DIR__, 3) . '/storage/emojis';
$emojiDirs[] = dirname(__DIR__, 2) . '/assets/emojis';
$emojiDirs = array_values(array_unique($emojiDirs));

$emojiDir = '';
$emojiFiles = [];
foreach ($emojiDirs as $candidateDir) {
    $candidateFiles = glob(rtrim($candidateDir, '/') . '/*.svg') ?: [];
    if (count($candidateFiles) > 0) {
        $emojiDir = $candidateDir;
        $emojiFiles = $candidateFiles;
        break;
    }
}

if ($emojiDir === '' && count($emojiDirs) > 0) {
    $emojiDir = $emojiDirs[0];
}

$emojiFileNames = array_map(static fn($path) => basename($path), $emojiFiles);
sort($emojiFileNames, SORT_STRING);

$attachmentAcceptedTypes = strtolower((string)(Setting::get('attachments_accepted_file_types') ?? 'png,jpg'));
$attachmentMaxSizeMb = (int)round(Attachment::maxFileSizeBytes() / (1024 * 1024));
$attachmentAcceptedExtensions = Attachment::acceptedExtensions();
$attachmentsEnabled = count($attachmentAcceptedExtensions) > 0;
$attachmentFileInputAccept = implode(',', array_map(fn($ext) => '.' . $ext, $attachmentAcceptedExtensions));

$isGroupChat = (($chat->type ?? 'personal') === 'group');
$isPersonalChat = !$isGroupChat;
$isGroupMember = (bool)($isGroupMember ?? true);
$isReadOnlyPublicViewer = (bool)($isReadOnlyPublicViewer ?? false);
$viewingHistory = !empty($historyAnchor);
$savedMessageIds = $isReadOnlyPublicViewer ? [] : SavedMessages::ids((int)$currentUserId);
$savedMessageLookup = array_fill_keys($savedMessageIds, true);
$isRequestablePreview = (bool)($isRequestablePreview ?? false);
$groupVisibility = strtolower((string)($groupVisibility ?? 'none'));
$currentUserJoinRequestStatus = strtolower((string)($currentUserJoinRequestStatus ?? ''));
$canApproveJoinRequests = (bool)($canApproveJoinRequests ?? false);
$pendingGroupJoinRequests = is_array($pendingGroupJoinRequests ?? null) ? $pendingGroupJoinRequests : [];
$groupMemberCount = (int)($groupMemberCount ?? count($members ?? []));
$groupMessageCount = (int)($groupMessageCount ?? 0);
$showChannelDialogs = $isGroupChat && ($isGroupMember || $isReadOnlyPublicViewer);
$channelDocumentCount = (int)($channelDocumentCount ?? 0);
$canSendMessages = (bool)($canSendMessages ?? true);
$messageRestrictionReason = (string)($messageRestrictionReason ?? '');
$canStartCalls = (bool)($canStartCalls ?? true);
$messageDisabledNoticeText = $chatLocale->text('ui.messaging_disabled');
if ($messageRestrictionReason === 'banned_user') {
    $messageDisabledNoticeText = $chatLocale->text('browser.messaging_target_banned');
} elseif ($messageRestrictionReason === 'not_friends') {
    $messageDisabledNoticeText = $chatLocale->text('browser.messaging_friend_required');
} elseif ($messageRestrictionReason === 'group_muted') {
    $messageDisabledNoticeText = $chatLocale->text('browser.messaging_muted');
} elseif ($messageRestrictionReason === 'group_members_only') {
    $messageDisabledNoticeText = $chatLocale->text('browser.messaging_join_required');
} elseif ($messageRestrictionReason === 'group_read_only_public') {
    $messageDisabledNoticeText = $chatLocale->text('browser.messaging_public_read_only');
}
$canReportChat = ((int)$chat->created_by !== (int)$currentUserId);
$isGroupOwner = $isGroupChat && ((int)$chat->created_by === (int)$currentUserId);
$isCurrentUserAdmin = (bool)($isCurrentUserAdmin ?? false);
$canTakeGroupOwnership = $isGroupChat && !$isGroupOwner && $isCurrentUserAdmin;
$isGroupModerator = false;
if ($isGroupChat && $isGroupMember) {
    foreach (($members ?? []) as $member) {
        if ((int)($member->id ?? 0) !== (int)$currentUserId) {
            continue;
        }
        $isGroupModerator = strtolower((string)($member->group_role ?? 'member')) === 'moderator';
        break;
    }
}
$canManageGroupSettings = $isGroupChat && ($isGroupOwner || $isCurrentUserAdmin);
$canModerateMembers = $isGroupChat && $isGroupMember && ($isGroupOwner || $isGroupModerator || $isCurrentUserAdmin);
$canManagePins = $isPersonalChat || ($isGroupMember && ($isGroupOwner || $isGroupModerator));
$canAddUsers = $isGroupChat && $canManageGroupSettings && $isGroupMember;
$canSetConversationNotifications = $isPersonalChat || $isGroupMember;
$hasChatActions = $canSetConversationNotifications || ($isGroupChat && $isCurrentUserAdmin) || $canReportChat;
$pinnedMessage = $pinnedMessage ?? null;
$activePoll = $activePoll ?? null;
$canCreatePoll = (bool)($canCreatePoll ?? false);
$autoCombineSystemMessages = (string)(Setting::get('system_messages_auto_combine_' . (int)$currentUserId) ?? '1') === '1';
$personalChatUserId = 0;
$personalChatUserNumber = '';
$personalChatStatusDotClass = null;
$personalChatStatusLabel = null;
$personalChatPeerUsername = '';
$currentUserUsername = '';

if ($isPersonalChat) {
    foreach (($members ?? []) as $member) {
        if ((int)($member->id ?? 0) === (int)$currentUserId) {
            $currentUserUsername = (string)($member->username ?? '');
            continue;
        }

        $personalChatUserId = (int)($member->id ?? 0);
        $personalChatUserNumber = preg_replace('/\D+/', '', (string)($member->user_number ?? ''));
        $personalChatStatusDotClass = (string)($member->effective_status_dot_class ?? 'bg-zinc-500');
        $personalChatStatusLabel = $chatLocale->text('ui.' . (User::normalizePresenceStatus($member->effective_status ?? null) ?? 'offline'));
        $personalChatPeerUsername = (string)($member->username ?? '');
        break;
    }
}

if ($currentUserUsername === '') {
    foreach (($members ?? []) as $member) {
        if ((int)($member->id ?? 0) === (int)$currentUserId) {
            $currentUserUsername = (string)($member->username ?? '');
            break;
        }
    }
}

$reactionCodeToLabel = \Causette\Chat\ReactionCatalog::labels($chatLocale);

$renderStoredMentionsToPlain = static function (string $content, $mentionMap): string {
    $map = [];
    if (is_object($mentionMap)) {
        $map = (array)$mentionMap;
    } elseif (is_array($mentionMap)) {
        $map = $mentionMap;
    }

    return preg_replace_callback('/@\[(\d{16})\|([a-z][a-z0-9]{3,31})\]/i', static function ($matches) use ($map) {
        $userNumber = (string)($matches[1] ?? '');
        $fallbackUsername = strtolower((string)($matches[2] ?? ''));
        $username = strtolower((string)($map[$userNumber] ?? $fallbackUsername));
        return '@' . $username;
    }, $content) ?? $content;
};
?>

    <div class="flex-1 flex flex-col h-full" id="chat-view" data-chat-id="<?= (int)$chat->id ?>" data-chat-number="<?= htmlspecialchars($chat->chat_number, ENT_QUOTES, 'UTF-8') ?>" data-chat-type="<?= htmlspecialchars($chat->type ?? 'personal', ENT_QUOTES, 'UTF-8') ?>" data-chat-owner-id="<?= (int)$chat->created_by ?>" data-current-user-id="<?= (int)$currentUserId ?>" data-first-unseen-message-id="<?= (int)($firstUnseenMessageId ?? 0) ?>" data-personal-user-id="<?= (int)$personalChatUserId ?>" data-can-send-messages="<?= $canSendMessages ? '1' : '0' ?>" data-message-restriction-reason="<?= htmlspecialchars($messageRestrictionReason, ENT_QUOTES, 'UTF-8') ?>" data-can-start-calls="<?= $canStartCalls ? '1' : '0' ?>" data-user-in-active-call="<?= !empty($isUserInActiveCall) ? '1' : '0' ?>" data-current-username="<?= htmlspecialchars($currentUserUsername, ENT_QUOTES, 'UTF-8') ?>" data-peer-username="<?= htmlspecialchars($personalChatPeerUsername, ENT_QUOTES, 'UTF-8') ?>" data-is-admin="<?= $isCurrentUserAdmin ? '1' : '0' ?>" data-group-edit-window="<?= htmlspecialchars($groupEditWindow ?? 'never', ENT_QUOTES, 'UTF-8') ?>" data-group-delete-window="<?= htmlspecialchars($groupDeleteWindow ?? 'never', ENT_QUOTES, 'UTF-8') ?>" data-group-visibility="<?= htmlspecialchars($groupVisibility, ENT_QUOTES, 'UTF-8') ?>" data-is-group-member="<?= $isGroupMember ? '1' : '0' ?>" data-is-group-moderator="<?= $isGroupModerator ? '1' : '0' ?>">
    <div class="chat-view-header h-16 border-b border-zinc-800 flex items-center px-3 sm:px-6 gap-2 justify-between">
        <div class="flex items-center gap-2 sm:gap-4 relative min-w-0">
            <div class="flex items-center gap-2 min-w-0">
                <?php if ($isPersonalChat && $personalChatUserNumber !== ''): ?>
                    <a href="<?= htmlspecialchars(base_url('/u/' . User::formatUserNumber($personalChatUserNumber)), ENT_QUOTES, 'UTF-8') ?>" class="font-semibold text-zinc-100 hover:text-zinc-100 hover:underline underline-offset-2 truncate">
                        <span id="chat-title"><?= htmlspecialchars($chatTitle ?? ('Chat #' . User::formatUserNumber($chat->chat_number)), ENT_QUOTES, 'UTF-8') ?></span>
                    </a>
                <?php else: ?>
                    <span id="chat-title" class="font-semibold truncate"><?= htmlspecialchars($chatTitle ?? ('Chat #' . User::formatUserNumber($chat->chat_number)), ENT_QUOTES, 'UTF-8') ?></span>
                <?php endif; ?>
                <?php if ($isPersonalChat && $personalChatStatusLabel !== null): ?>
                    <span id="chat-title-status-dot" class="presence-dot inline-block w-2 h-2 rounded-full <?= htmlspecialchars($personalChatStatusDotClass ?? 'bg-zinc-500', ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($personalChatStatusLabel ?? $chatLocale->text('ui.offline'), ENT_QUOTES, 'UTF-8') ?>"></span>
                <?php endif; ?>
            </div>
            <?php if ($hasChatActions): ?>
            <button type="button" id="chat-header-menu-toggle" class="w-8 h-8 shrink-0 rounded-lg bg-zinc-800 hover:bg-zinc-700 border border-zinc-700 text-zinc-300" aria-label="<?= $chatLabel('actions_menu') ?>" aria-expanded="false" aria-controls="chat-header-menu">
                <i class="fa-solid fa-ellipsis-vertical"></i>
            </button>
            <div id="chat-header-menu" class="hidden absolute top-full left-0 mt-2 min-w-44 bg-zinc-900 border border-zinc-700 rounded-xl shadow-2xl p-1 z-30">
                <?php if ($canSetConversationNotifications): ?>
                    <button type="button" data-chat-action="mark-unread" class="w-full text-left text-sm px-3 py-2 rounded-lg hover:bg-zinc-800"><?= $tr('ui.mark_conversation_unread') ?></button>
                    <?php $notificationMode = ConversationNotifications::mode((int)$chat->id, (int)$currentUserId); ?>
                    <div class="px-3 py-2 text-sm">
                        <label for="chat-notification-mode" class="block"><?= $tr('ui.chat_notification_mode') ?></label>
                        <select id="chat-notification-mode" class="mt-1 bg-zinc-800 border border-zinc-700 rounded-lg px-2 py-1" aria-describedby="chat-notification-status">
                            <?php foreach (ConversationNotifications::MODES as $mode => $label): ?>
                                <option value="<?= $mode ?>"<?= $mode === $notificationMode ? ' selected' : '' ?>><?= $tr($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div id="chat-notification-status" role="status"></div>
                    </div>
                <?php endif; ?>
                <?php if ($isGroupChat): ?>
                <?php if ($canAddUsers): ?>
                <button type="button" data-chat-action="add-user" class="w-full text-left text-sm px-3 py-2 rounded-lg hover:bg-zinc-800"><?= $tr('ui.add_user') ?></button>
                <?php endif; ?>
                <?php if ($canCreatePoll): ?>
                <button type="button" data-chat-action="create-poll" class="w-full text-left text-sm px-3 py-2 rounded-lg hover:bg-zinc-800"><?= $chatLabel('create_poll') ?></button>
                <?php endif; ?>
                <?php if ($canManageGroupSettings): ?>
                <button type="button" data-chat-action="rename-chat" class="w-full text-left text-sm px-3 py-2 rounded-lg hover:bg-zinc-800"><?= $tr('ui.rename_chat') ?></button>
                <?php endif; ?>
                <?php if ($canManageGroupSettings): ?>
                <button type="button" data-chat-action="group-settings" class="w-full text-left text-sm px-3 py-2 rounded-lg hover:bg-zinc-800"><?= $tr('ui.group_settings') ?></button>
                <?php endif; ?>
                <?php if ($canTakeGroupOwnership): ?>
                <button type="button" data-chat-action="take-ownership" class="w-full text-left text-sm px-3 py-2 rounded-lg hover:bg-zinc-800"><?= $tr('ui.take_ownership') ?></button>
                <?php endif; ?>
                <?php if ($isGroupMember): ?>
                <button type="button" data-chat-action="leave-group" class="w-full text-left text-sm px-3 py-2 rounded-lg hover:bg-zinc-800 text-red-300"><?= $tr('ui.leave_group') ?></button>
                <?php endif; ?>
                <?php if ($canManageGroupSettings): ?>
                <button type="button" data-chat-action="delete-group" class="w-full text-left text-sm px-3 py-2 rounded-lg hover:bg-zinc-800 text-red-300"><?= $tr('ui.delete_group') ?></button>
                <?php endif; ?>
                <?php endif; ?>
                <?php if ($canReportChat): ?>
                <button type="button" data-chat-action="report-chat" class="w-full text-left text-sm px-3 py-2 rounded-lg hover:bg-zinc-800 text-red-300"><?= $tr('ui.report_chat') ?></button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="flex shrink-0 items-center gap-1 sm:gap-4">
            <?php if ($showChannelDialogs): ?>
                <button type="button" class="channel-header-action" aria-haspopup="dialog" aria-controls="channel-members-dialog"
                        aria-label="<?= $tr('chat.channel_members_count', ['count' => $groupMemberCount]) ?>" title="<?= $chatLabel('channel_members') ?>">
                    <i class="fa-solid fa-users" aria-hidden="true"></i><span aria-hidden="true"><?= $groupMemberCount ?></span>
                </button>
                <button type="button" class="channel-header-action" aria-haspopup="dialog" aria-controls="channel-documents-dialog"
                        aria-label="<?= $tr('chat.channel_documents_count', ['count' => $channelDocumentCount]) ?>" title="<?= $chatLabel('channel_documents') ?>"
                        data-count-label="<?= $tr('chat.channel_documents_count', ['count' => '{count}']) ?>">
                    <i class="fa-solid fa-file" aria-hidden="true"></i><span data-channel-documents-count aria-hidden="true"><?= $channelDocumentCount ?></span>
                </button>
            <?php endif; ?>
            <?php if (!$isReadOnlyPublicViewer && !$isRequestablePreview): ?>
                <a class="chat-search-link" href="<?= htmlspecialchars(base_url('/search?mode=messages&q=in%3A' . rawurlencode($chat->chat_number)), ENT_QUOTES, 'UTF-8') ?>" title="<?= $tr('ui.search_this_conversation') ?>" aria-label="<?= $tr('ui.search_this_conversation') ?>"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i></a>
            <?php endif; ?>
            <button id="start-voice-call-button" type="button" data-app-action="start-voice-call" class="causette-accent hover:text-emerald-300 <?= $canStartCalls ? '' : 'opacity-50 cursor-not-allowed' ?> <?= !empty($isUserInActiveCall) ? 'hidden' : '' ?>" title="<?= $tr($canStartCalls ? 'calls.start_call' : 'calls.cannot_call_banned_user') ?>" aria-label="<?= $tr('calls.start_call') ?>" <?= $canStartCalls ? '' : 'disabled' ?>><i class="fa fa-phone text-2xl" aria-hidden="true"></i></button>
        </div>
    </div>
    <?php if ($isGroupChat && $isRequestablePreview): ?>
    <div class="px-6 py-4 border-b border-zinc-800">
        <div class="bg-zinc-900 border border-zinc-700 rounded-2xl p-4">
            <div class="text-sm text-zinc-300"><?= $tr('ui.this_group_is_requestable') ?></div>
            <div class="mt-2 text-sm text-zinc-400"><?= $tr('ui.chat_summary', ['members' => (int)$groupMemberCount, 'messages' => (int)$groupMessageCount]) ?></div>
            <div class="mt-4 flex items-center gap-3">
                <?php if ($currentUserJoinRequestStatus === 'pending'): ?>
                    <button type="button" id="cancel-group-join-request" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-100"><?= $tr('ui.cancel_request') ?></button>
                    <span class="text-xs text-zinc-500"><?= $tr('ui.request_pending_approval') ?></span>
                <?php else: ?>
                    <button type="button" id="request-group-join" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white"><?= $tr('ui.request_access') ?></button>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($isGroupChat && $isReadOnlyPublicViewer): ?>
    <div class="px-6 py-3 border-b border-zinc-800 text-sm text-zinc-400">
        <?= $tr('ui.public_read_only_view_join_the') ?>
        <div class="mt-2 flex items-center gap-3">
            <?php if ($currentUserJoinRequestStatus === 'pending'): ?>
                <button type="button" id="cancel-group-join-request" class="px-3 py-1.5 rounded-lg bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-100 text-xs"><?= $tr('ui.cancel_request') ?></button>
            <?php else: ?>
                <button type="button" id="request-group-join" class="px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-xs"><?= $tr('ui.request_to_join') ?></button>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($isGroupChat && $canApproveJoinRequests && count($pendingGroupJoinRequests) > 0): ?>
    <div class="px-6 py-3 border-b border-zinc-800 text-sm">
        <div class="text-xs uppercase tracking-wide text-zinc-400 mb-2"><?= $tr('ui.pending_join_requests') ?></div>
        <div class="flex flex-wrap gap-2">
            <?php foreach ($pendingGroupJoinRequests as $pendingJoin): ?>
                <span class="inline-flex items-center gap-2 bg-zinc-800 border border-zinc-700 rounded-full px-3 py-1" data-join-request-user-id="<?= (int)$pendingJoin->requester_user_id ?>">
                    <span class="text-zinc-200"><?= htmlspecialchars((string)$pendingJoin->username, ENT_QUOTES, 'UTF-8') ?></span>
                    <button type="button" class="text-emerald-300 hover:text-emerald-200" data-app-action="approve-group-join" data-user-id="<?= (int)$pendingJoin->requester_user_id ?>"><?= $tr('ui.approve') ?></button>
                    <button type="button" class="text-red-300 hover:text-red-200" data-app-action="deny-group-join" data-user-id="<?= (int)$pendingJoin->requester_user_id ?>"><?= $tr('ui.deny') ?></button>
                </span>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
    <?php if ($showChannelDialogs): ?>
    <?php $otherMembersCount = count(array_filter($members ?? [], fn($m) => (int)$m->id !== (int)$currentUserId)); ?>
    <?php
        $groupMembersOrdered = [];
        $groupMembers = is_array($members ?? null) ? $members : [];
        $selfMember = null;
        foreach ($groupMembers as $groupMember) {
            if ((int)($groupMember->id ?? 0) === (int)$currentUserId) {
                $selfMember = $groupMember;
                continue;
            }
            $groupMembersOrdered[] = $groupMember;
        }
        if ($selfMember) {
            array_unshift($groupMembersOrdered, $selfMember);
        }
    ?>
    <dialog id="channel-members-dialog" class="conversation-switcher channel-members-dialog" aria-labelledby="channel-members-title">
        <div class="conversation-switcher-heading">
            <h2 id="channel-members-title"><?= $chatLabel('channel_members') ?></h2>
            <form method="dialog"><button type="submit" class="conversation-switcher-close" aria-label="<?= $tr('ui.close') ?>" autofocus><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></form>
        </div>
        <div id="group-members" class="grid gap-2 text-sm">
            <?php foreach ($groupMembersOrdered as $member): ?>
                <?php $memberIsSelf = (int)($member->id ?? 0) === (int)$currentUserId; ?>
                <?php $memberIsInCall = (int)($member->is_in_group_call ?? 0) === 1; ?>
                <?php $friendLabel = $chatLocale->text($memberIsSelf ? 'ui.you' : (((int)($member->is_friend ?? 0) === 1) ? 'ui.friend_status' : 'ui.not_friend_status')); ?>
                <div class="group-member-chip flex items-center gap-2 rounded-lg px-3 py-1 border <?= $memberIsSelf ? 'bg-zinc-700 border-zinc-600' : 'bg-zinc-800 border-zinc-700' ?> <?= $memberIsInCall ? 'border-b-2 border-b-emerald-400' : '' ?>" data-group-member-user-id="<?= (int)$member->id ?>" data-group-member-in-call="<?= $memberIsInCall ? '1' : '0' ?>" data-group-member-username="<?= htmlspecialchars((string)$member->username, ENT_QUOTES, 'UTF-8') ?>">
                    <span class="presence-dot inline-block w-1.5 h-1.5 rounded-full <?= htmlspecialchars($member->effective_status_dot_class ?? 'bg-zinc-500', ENT_QUOTES, 'UTF-8') ?>" title="<?= $tr('ui.' . (User::normalizePresenceStatus($member->effective_status ?? null) ?? 'offline')) ?>"></span>
                    <a href="<?= htmlspecialchars(base_url('/u/' . User::formatUserNumber($member->user_number)), ENT_QUOTES, 'UTF-8') ?>" class="font-bold hover:underline underline-offset-2" title="<?= htmlspecialchars($friendLabel, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($member->username, ENT_QUOTES, 'UTF-8') ?></a>
                    <?php if ((int)$member->id === (int)$chat->created_by): ?>
                    <i class="fa-solid fa-crown causette-accent" title="<?= $tr('ui.group_owner') ?>" aria-label="<?= $tr('ui.group_owner') ?>"></i>
                    <?php elseif (strtolower((string)($member->group_role ?? 'member')) === 'moderator'): ?>
                    <i class="fa-solid fa-shield-halved text-sky-300" title="<?= $tr('ui.moderator') ?>" aria-label="<?= $tr('ui.moderator') ?>"></i>
                    <?php endif; ?>
                    <?php if ((int)($member->is_group_muted ?? 0) === 1): ?>
                    <i class="fa-solid fa-volume-xmark text-amber-300" title="<?= $tr('ui.muted') ?>" aria-label="<?= $tr('ui.muted') ?>"></i>
                    <?php endif; ?>
                    <?php
                        $memberId = (int)$member->id;
                        $memberUsernameHtml = htmlspecialchars((string)$member->username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $memberIsSelf = $memberId === (int)$currentUserId;
                        $memberIsOwner = $memberId === (int)$chat->created_by;
                        $memberIsModerator = strtolower((string)($member->group_role ?? 'member')) === 'moderator';
                        $canPokeMember = $isGroupMember && !$memberIsSelf;
                        $canRoleManageMember = $canManageGroupSettings && !$memberIsOwner && !$memberIsSelf;
                        $canMuteManageMember = $canModerateMembers && !$memberIsOwner && !$memberIsModerator && !$memberIsSelf;
                        $canRemoveMember = $canModerateMembers && !$memberIsOwner && !$memberIsSelf;
                        $hasMemberManageActions = $canRoleManageMember || $canMuteManageMember || $canRemoveMember;
                    ?>
                    <?php if ($hasMemberManageActions || $canPokeMember): ?>
                    <div class="relative ml-auto inline-flex items-center">
                        <button
                            type="button"
                            class="inline-flex items-center justify-center w-6 h-6 rounded-full text-zinc-300 hover:text-zinc-100 hover:bg-zinc-700/70<?= $hasMemberManageActions ? '' : ' hidden' ?>"
                            title="<?= $tr('ui.user_actions') ?>"
                            aria-label="<?= $tr('ui.user_actions') ?>"
                            aria-expanded="false"
                            aria-controls="group-member-menu-<?= $memberId ?>"
                            data-group-member-menu-toggle
                            <?= $hasMemberManageActions ? '' : 'data-group-member-call-only' ?>
                            data-menu-id="group-member-menu-<?= $memberId ?>"
                        >
                            <i class="fa-solid fa-ellipsis-vertical" aria-hidden="true"></i>
                        </button>
                        <div id="group-member-menu-<?= $memberId ?>" data-group-member-menu class="hidden absolute right-0 top-full mt-2 min-w-44 bg-zinc-900 border border-zinc-700 rounded-xl shadow-2xl p-2 z-30">
                            <?php if ($canPokeMember): ?>
                            <button type="button" data-group-member-action class="hidden w-full text-left px-3 py-2.5 min-h-10 rounded-lg hover:bg-zinc-800 text-sm text-emerald-300" data-app-action="poke-group-member" data-user-id="<?= $memberId ?>" data-username="<?= $memberUsernameHtml ?>">
                                <i class="fa-solid fa-hand-point-right mr-2" aria-hidden="true"></i><?= $tr('ui.poke') ?>
                            </button>
                            <?php endif; ?>
                            <?php if ($canRoleManageMember): ?>
                                <?php if ($memberIsModerator): ?>
                                <button type="button" data-group-member-action class="w-full text-left px-3 py-2.5 min-h-10 rounded-lg hover:bg-zinc-800 text-sm text-sky-300" data-app-action="demote-group-moderator" data-user-id="<?= $memberId ?>" data-username="<?= $memberUsernameHtml ?>">
                                    <i class="fa-solid fa-user-minus mr-2" aria-hidden="true"></i><?= $tr('ui.demote') ?>
                                </button>
                                <?php else: ?>
                                <button type="button" data-group-member-action class="w-full text-left px-3 py-2.5 min-h-10 rounded-lg hover:bg-zinc-800 text-sm text-sky-300" data-app-action="promote-group-moderator" data-user-id="<?= $memberId ?>" data-username="<?= $memberUsernameHtml ?>">
                                    <i class="fa-solid fa-user-shield mr-2" aria-hidden="true"></i><?= $tr('ui.promote') ?>
                                </button>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($canMuteManageMember): ?>
                                <?php if ((int)($member->is_group_muted ?? 0) === 1): ?>
                                <button type="button" data-group-member-action class="w-full text-left px-3 py-2.5 min-h-10 rounded-lg hover:bg-zinc-800 text-sm text-amber-300" data-app-action="unmute-group-member" data-user-id="<?= $memberId ?>" data-username="<?= $memberUsernameHtml ?>">
                                    <i class="fa-solid fa-volume-high mr-2" aria-hidden="true"></i><?= $tr('ui.unmute') ?>
                                </button>
                                <?php else: ?>
                                <button type="button" data-group-member-action class="w-full text-left px-3 py-2.5 min-h-10 rounded-lg hover:bg-zinc-800 text-sm text-amber-300" data-app-action="mute-group-member" data-user-id="<?= $memberId ?>" data-username="<?= $memberUsernameHtml ?>">
                                    <i class="fa-solid fa-volume-xmark mr-2" aria-hidden="true"></i><?= $tr('ui.mute') ?>
                                </button>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if ($canRemoveMember): ?>
                                <button type="button" data-group-member-action class="w-full text-left px-3 py-2.5 min-h-10 rounded-lg hover:bg-zinc-800 text-sm text-red-300" data-app-action="remove-group-member" data-user-id="<?= $memberId ?>" data-username="<?= $memberUsernameHtml ?>">
                                    <i class="fa-solid fa-trash mr-2" aria-hidden="true"></i><?= $tr('ui.delete') ?>
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <?php if ($otherMembersCount === 0 && $canAddUsers): ?>
                <button type="button" data-app-action="open-add-user" class="inline-flex items-center gap-1.5 bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 rounded-full px-3 py-1 text-zinc-300 hover:text-zinc-100">
                    <i class="fa-solid fa-plus text-xs"></i> <?= $tr('ui.add_user') ?>
                </button>
            <?php endif; ?>
        </div>
    </dialog>
    <dialog id="channel-documents-dialog" class="conversation-switcher" aria-labelledby="channel-documents-title"
            data-endpoint="<?= htmlspecialchars(base_path('/api/chat/' . (int)$chat->id . '/documents'), ENT_QUOTES, 'UTF-8') ?>"
            data-message-path="<?= htmlspecialchars(base_path('/c/' . User::formatUserNumber($chat->chat_number)), ENT_QUOTES, 'UTF-8') ?>"
            data-loading="<?= $tr('ui.loading_page') ?>" data-empty="<?= $chatLabel('channel_documents_empty') ?>"
            data-failed="<?= $chatLabel('channel_documents_failed') ?>" data-fallback-name="<?= $tr('browser.attachment_label') ?>">
        <div class="conversation-switcher-heading">
            <h2 id="channel-documents-title"><?= $chatLabel('channel_documents') ?></h2>
            <form method="dialog"><button type="submit" class="conversation-switcher-close" aria-label="<?= $tr('ui.close') ?>" autofocus><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></form>
        </div>
        <ul class="grid gap-1" data-channel-documents-list></ul>
        <p data-channel-documents-status role="status" class="text-sm text-zinc-400"></p>
        <button type="button" data-channel-documents-more class="channel-header-action mt-2" hidden><?= $chatLabel('channel_documents_more') ?></button>
        <button type="button" data-channel-documents-retry class="channel-header-action mt-2" hidden><?= $chatLabel('channel_documents_retry') ?></button>
    </dialog>
    <?php endif; ?>
    <?php if (!$isRequestablePreview): ?>
    <?php
        $initialPinnedMessageId = (int)($pinnedMessage->id ?? 0);
        $pinnedBotName = (string)($pinnedMessage->bot_name ?? '');
        $initialPinnedMessageUsername = $pinnedBotName !== ''
            ? $chatLocale->text('browser.bot_name', ['name' => $pinnedBotName])
            : (string)($pinnedMessage->username ?? $chatLocale->text('chat.unknown_user'));
        $initialPinnedMessageContent = (string)($pinnedMessage->content ?? '');
        $initialPinnedMessageCreatedAt = (string)($pinnedMessage->created_at ?? '');
        $initialPinnedMessageMentionMap = json_encode((object)($pinnedMessage->mention_map ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $initialActivePollId = (int)($activePoll->id ?? 0);
    ?>
    <div id="pinned-message-banner" class="<?= $initialPinnedMessageId > 0 ? '' : 'hidden' ?> px-6 py-3 border-b border-zinc-800 bg-zinc-900/70 transition-all duration-200 ease-out" data-pinned-message-id="<?= $initialPinnedMessageId ?>">
        <div class="flex items-start justify-between gap-4 group">
            <div class="min-w-0">
                <div class="text-xs uppercase tracking-wide text-zinc-400"><?= $chatLabel('pinned') ?></div>
                <div class="mt-1 text-sm text-zinc-300">
                    <span id="pinned-message-username" class="font-semibold"><?= htmlspecialchars($initialPinnedMessageUsername, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                    <span class="text-zinc-500">·</span>
                    <span id="pinned-message-time" class="text-zinc-500"><?= htmlspecialchars(DisplayPreferences::formatTimestamp($initialPinnedMessageCreatedAt), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span>
                </div>
                <div id="pinned-message-content" class="text-sm text-zinc-200 leading-6 line-clamp-2" data-raw-content="<?= htmlspecialchars($initialPinnedMessageContent, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-mention-map="<?= htmlspecialchars($initialPinnedMessageMentionMap, ENT_QUOTES, 'UTF-8') ?>">
                    <?= nl2br(htmlspecialchars($renderStoredMentionsToPlain($initialPinnedMessageContent, $pinnedMessage->mention_map ?? []), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?>
                </div>
            </div>
            <div class="message-actions flex items-center gap-4 md:opacity-0 md:group-hover:opacity-100 md:pointer-events-none md:group-hover:pointer-events-auto md:transition-opacity md:duration-150 md:ease-out">
                <button type="button" id="pinned-message-goto" class="inline-flex items-center gap-1.5 text-sm text-zinc-400 hover:text-zinc-200" title="<?= $chatLabel('goto_pin') ?>" aria-label="<?= $chatLabel('goto_pin') ?>">
                    <i class="fa-solid fa-highlighter" aria-hidden="true"></i>
                    <span class="hidden md:inline"><?= $chatLabel('goto_pin') ?></span>
                </button>
                <button type="button" id="pinned-message-unpin" class="items-center gap-1.5 text-sm text-zinc-400 hover:text-zinc-200<?= $canManagePins ? '' : ' hidden' ?>"<?= $canManagePins ? '' : ' disabled' ?> title="<?= $chatLabel('unpin') ?>" aria-label="<?= $chatLabel('unpin') ?>">
                    <i class="fa-solid fa-thumbtack-slash" aria-hidden="true"></i>
                    <span class="hidden md:inline"><?= $chatLabel('unpin') ?></span>
                </button>
            </div>
        </div>
    </div>
    <div id="active-poll-banner" class="<?= $initialActivePollId > 0 ? '' : 'hidden' ?> px-6 py-3 border-b border-zinc-800 bg-zinc-900/70" data-active-poll-id="<?= $initialActivePollId ?>">
        <div class="flex items-start justify-between gap-4">
            <div class="min-w-0 w-full">
                <div class="text-xs uppercase tracking-wide text-zinc-400"><?= $chatLabel('active_poll') ?></div>
                <div id="active-poll-question" class="mt-1 text-sm font-semibold text-zinc-100"></div>
                <div id="active-poll-meta" class="mt-1 text-xs text-zinc-500"></div>
                <div id="active-poll-options" class="mt-3 max-h-48 overflow-y-auto space-y-2"></div>
            </div>
            <div class="flex items-center">
                <button type="button" id="active-poll-expire" class="hidden inline-flex items-center gap-1.5 text-sm text-zinc-400 hover:text-zinc-200" title="<?= $chatLabel('expire_poll') ?>" aria-label="<?= $chatLabel('expire_poll') ?>">
                    <i class="fa-solid fa-clock" aria-hidden="true"></i>
                    <span class="hidden md:inline"><?= $chatLabel('expire') ?></span>
                </button>
            </div>
        </div>
    </div>
    <?php if ($viewingHistory): ?>
        <div class="chat-history-banner" data-chat-history>
            <span><?= $tr('ui.viewing_message_history') ?></span>
            <a href="<?= htmlspecialchars(base_url('/c/' . User::formatUserNumber($chat->chat_number)), ENT_QUOTES, 'UTF-8') ?>"><?= $tr('ui.back_to_current_messages') ?></a>
        </div>
    <?php endif; ?>
    <div id="messages" class="flex-1 p-6 overflow-y-auto">
        <?php
            $previousUserId = null;
            $previousWasSystemEvent = false;
            $clusterStarts = [];
            $prevClusterUserId = null;
            foreach ($messages as $index => $messageForCluster) {
                if (($messageForCluster->is_system_event ?? false) || (string)($messageForCluster->bot_name ?? '') !== '') {
                    $clusterStarts[$index] = false;
                    $prevClusterUserId = null;
                    continue;
                }
                $clusterStarts[$index] = ($prevClusterUserId === null) || ($prevClusterUserId !== (int)$messageForCluster->user_id);
                $prevClusterUserId = (int)$messageForCluster->user_id;
            }
            unset($prevClusterUserId);

            $latestClusterIndexByUser = [];
            for ($index = count($messages) - 1; $index >= 0; $index--) {
                if ($messages[$index]->is_system_event ?? false) {
                    continue;
                }
                if (!($clusterStarts[$index] ?? false)) {
                    continue;
                }

                $clusterUserId = (int)$messages[$index]->user_id;
                if (!isset($latestClusterIndexByUser[$clusterUserId])) {
                    $latestClusterIndexByUser[$clusterUserId] = $index;
                }
            }

            $buildSystemEventGroupKey = static function (int $chatId, array $runMessages): string {
                $firstMessage = $runMessages[0] ?? null;
                $lastMessage = $runMessages[count($runMessages) - 1] ?? null;
                $firstId = (int)($firstMessage->id ?? 0);
                $lastId = (int)($lastMessage->id ?? 0);
                $firstTimestamp = (string)($firstMessage->created_at ?? '');
                $lastTimestamp = (string)($lastMessage->created_at ?? '');
                $rawFingerprint = $chatId . '|' . $firstId . '|' . $lastId . '|' . count($runMessages) . '|' . $firstTimestamp . '|' . $lastTimestamp;
                $hash = 7;
                $length = strlen($rawFingerprint);
                for ($charIndex = 0; $charIndex < $length; $charIndex++) {
                    $hash = (($hash * 31) + ord($rawFingerprint[$charIndex])) & 0xFFFFFFFF;
                }

                return $chatId . '-' . $firstId . '-' . $lastId . '-' . count($runMessages) . '-' . dechex($hash);
            };

            $displayEntries = [];
            $messageCount = count($messages);
            $messageIndex = 0;
            while ($messageIndex < $messageCount) {
                $candidate = $messages[$messageIndex];
                if (!($candidate->is_system_event ?? false)) {
                    $displayEntries[] = [
                        'type' => 'message',
                        'message' => $candidate,
                        'message_index' => $messageIndex,
                    ];
                    $messageIndex++;
                    continue;
                }

                $runStart = $messageIndex;
                while ($messageIndex < $messageCount && ($messages[$messageIndex]->is_system_event ?? false)) {
                    $messageIndex++;
                }

                $runMessages = array_slice($messages, $runStart, $messageIndex - $runStart);
                $runContainsPollEvent = false;
                foreach ($runMessages as $runMessageCandidate) {
                    $runEventType = strtolower(trim((string)($runMessageCandidate->event_type ?? '')));
                    if ($runEventType === 'poll_created' || $runEventType === 'poll_expired') {
                        $runContainsPollEvent = true;
                        break;
                    }
                }

                if (!$autoCombineSystemMessages || count($runMessages) <= 2 || $runContainsPollEvent) {
                    foreach ($runMessages as $runOffset => $runMessage) {
                        $displayEntries[] = [
                            'type' => 'system_message',
                            'message' => $runMessage,
                            'message_index' => $runStart + $runOffset,
                            'group_key' => '',
                            'is_collapsible_middle' => false,
                            'hidden_by_default' => false,
                        ];
                    }
                    continue;
                }

                $groupKey = $buildSystemEventGroupKey((int)($chat->id ?? 0), $runMessages);
                $hiddenCount = max(0, count($runMessages) - 2);

                $displayEntries[] = [
                    'type' => 'system_message',
                    'message' => $runMessages[0],
                    'message_index' => $runStart,
                    'group_key' => $groupKey,
                    'is_collapsible_middle' => false,
                    'hidden_by_default' => false,
                ];

                $displayEntries[] = [
                    'type' => 'system_toggle',
                    'group_key' => $groupKey,
                    'hidden_count' => $hiddenCount,
                ];

                for ($middleIndex = 1; $middleIndex < count($runMessages) - 1; $middleIndex++) {
                    $displayEntries[] = [
                        'type' => 'system_message',
                        'message' => $runMessages[$middleIndex],
                        'message_index' => $runStart + $middleIndex,
                        'group_key' => $groupKey,
                        'is_collapsible_middle' => true,
                        'hidden_by_default' => true,
                    ];
                }

                $displayEntries[] = [
                    'type' => 'system_message',
                    'message' => $runMessages[count($runMessages) - 1],
                    'message_index' => $messageIndex - 1,
                    'group_key' => $groupKey,
                    'is_collapsible_middle' => false,
                    'hidden_by_default' => false,
                ];
            }
        ?>
        <?php $previousTimelineTimestamp = ''; ?>
        <?php foreach ($displayEntries as $entry): ?>
            <?php if (($entry['type'] ?? '') === 'system_toggle'): ?>
                <?php
                    $systemToggleGroupKey = (string)($entry['group_key'] ?? '');
                    $systemToggleHiddenCount = max(0, (int)($entry['hidden_count'] ?? 0));
                    $systemToggleLabel = $chatLocale->text(
                        $systemToggleHiddenCount === 1 ? 'chat.system_events_show_one' : 'chat.system_events_show_other',
                        ['count' => $systemToggleHiddenCount],
                    );
                ?>
                <div class="flex gap-3 mt-1">
                    <div class="w-10 shrink-0"><div class="w-10 h-1"></div></div>
                    <div class="min-w-0 flex-1">
                        <button
                            type="button"
                            class="js-system-events-toggle text-xs text-zinc-500 hover:text-zinc-300"
                            data-system-event-group-key="<?= htmlspecialchars($systemToggleGroupKey, ENT_QUOTES, 'UTF-8') ?>"
                            data-system-event-hidden-count="<?= $systemToggleHiddenCount ?>"
                            aria-expanded="false"
                        >
                            <span class="js-system-events-toggle-label"><?= htmlspecialchars($systemToggleLabel, ENT_QUOTES, 'UTF-8') ?></span>
                        </button>
                    </div>
                </div>
                <?php $previousWasSystemEvent = true; $previousUserId = null; continue; ?>
            <?php endif; ?>

            <?php if (($entry['type'] ?? '') === 'system_message'): ?>
                <?php
                    $message = $entry['message'];
                    $systemEntryGroupKey = (string)($entry['group_key'] ?? '');
                    $isSystemEntryCollapsibleMiddle = !empty($entry['is_collapsible_middle']);
                    $isSystemEntryHiddenByDefault = !empty($entry['hidden_by_default']);
                    $systemEntryExtraAttributes = $isSystemEntryCollapsibleMiddle
                        ? ' data-system-event-group-key="' . htmlspecialchars($systemEntryGroupKey, ENT_QUOTES, 'UTF-8') . '" data-system-event-hidden="1"'
                        : '';
                ?>
                <?php
                    $systemEventType = (string)($message->event_type ?? '');
                    $isPollCreatedEvent = $systemEventType === 'poll_created';
                    $isPollExpiredEvent = $systemEventType === 'poll_expired';
                    $isStandalonePollEvent = $isPollCreatedEvent || $isPollExpiredEvent;
                    $isNewSystemCluster = $isStandalonePollEvent ? true : !$previousWasSystemEvent;
                    $isCallSystemEvent = strpos($systemEventType, 'call_') === 0;
                    $sysFullTimestamp = (string)($message->created_at ?? '');
                    $earlierTimelineTimestamp = $previousTimelineTimestamp;
                    $sysCompactTimestamp = DisplayPreferences::formatTimelineTimestamp($sysFullTimestamp, $earlierTimelineTimestamp);
                    if (!$isSystemEntryHiddenByDefault) $previousTimelineTimestamp = $sysFullTimestamp;
                    $systemContentRaw = \Causette\Calls\CallHistoryText::localize(
                        $systemEventType,
                        (string)($message->content ?? ''),
                    );

                    $systemAvatarIcon = 'fa-comments';
                    $systemHeaderLabel = 'Causette';

                    if ($isPollCreatedEvent) {
                        $systemAvatarIcon = 'fa-square-poll-horizontal';

                        $systemLines = preg_split('/\R/u', $systemContentRaw) ?: [$systemContentRaw];
                        $firstLine = (string)($systemLines[0] ?? '');
                        if (preg_match('/^Poll created by\s+(.+?):\s*(.*)$/u', $firstLine, $matches)) {
                            $creatorName = trim((string)($matches[1] ?? ''));
                            $question = trim((string)($matches[2] ?? ''));
                            $systemHeaderLabel = $chatLocale->text('chat.poll_created_by', [
                                'creator' => $creatorName !== '' ? $creatorName : $chatLocale->text('chat.unknown_user'),
                            ]);
                            $systemLines[0] = $question;
                            $systemContentRaw = trim(implode("\n", $systemLines));
                        }
                    } elseif ($isPollExpiredEvent) {
                        $systemAvatarIcon = 'fa-square-poll-horizontal';
                        $systemHeaderLabel = $chatLocale->text('chat.poll_expired');
                    }

                    $systemContentRaw = GroupHistoryText::localize($systemEventType, $systemContentRaw, $chatLocale);
                    $systemContentEscaped = htmlspecialchars($systemContentRaw, ENT_QUOTES, 'UTF-8');
                    $systemContentHtml = preg_replace_callback(
                        '#/c/\d{4}-\d{4}-\d{4}-\d{4}/delete#',
                        static function ($matches) {
                            $path = (string)($matches[0] ?? '');
                            return '<a href="' . htmlspecialchars($path, ENT_QUOTES, 'UTF-8') . '" class="text-red-400 hover:text-red-300 hover:underline underline-offset-2">' . \Causette\Localization\Locale::current()->html('ui.delete_chat') . '</a>';
                        },
                        $systemContentEscaped
                    );
                    if (!is_string($systemContentHtml) || $systemContentHtml === '') {
                        $systemContentHtml = $systemContentEscaped;
                    }
                ?>
                <div class="flex gap-3 <?= $isNewSystemCluster ? 'mt-4' : 'mt-1' ?><?= $isSystemEntryHiddenByDefault ? ' hidden' : '' ?>"<?= $systemEntryExtraAttributes ?>>
                    <div class="w-10 shrink-0">
                        <?php if ($isNewSystemCluster): ?>
                            <div class="w-10 h-10 rounded-full border border-zinc-700 bg-zinc-900 text-zinc-400 flex items-center justify-center font-semibold mt-0.5"><i class="fa-solid <?= htmlspecialchars($systemAvatarIcon, ENT_QUOTES, 'UTF-8') ?> text-xs" aria-hidden="true"></i></div>
                        <?php else: ?>
                            <div class="w-10 h-10"></div>
                        <?php endif; ?>
                    </div>
                    <div class="min-w-0 flex-1">
                        <?php if ($isNewSystemCluster): ?>
                            <div class="flex items-center gap-2 mb-0.5">
                                <span class="text-sm font-semibold leading-5 text-zinc-400"><?= htmlspecialchars($systemHeaderLabel, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                        <?php endif; ?>
                        <div class="text-zinc-400 text-[15px] leading-6"><?= $systemContentHtml ?></div>
                        <div class="relative mt-0.5">
                            <div class="text-xs flex items-center gap-3">
                                <span class="text-zinc-500" data-timeline-time data-utc="<?= htmlspecialchars($sysFullTimestamp, ENT_QUOTES, 'UTF-8') ?>" data-previous-utc="<?= htmlspecialchars($earlierTimelineTimestamp, ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($sysFullTimestamp, ENT_QUOTES, 'UTF-8') ?>"<?= $sysCompactTimestamp === '' ? ' hidden' : '' ?>><?= htmlspecialchars($sysCompactTimestamp, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                        </div>
                    </div>
                </div>
                <?php $previousWasSystemEvent = !$isStandalonePollEvent; $previousUserId = null; continue; ?>
            <?php endif; ?>
            <?php $message = $entry['message']; $index = (int)($entry['message_index'] ?? -1); ?>
            <?php
                $botName = (string)($message->bot_name ?? '');
                $isBot = $botName !== '';
                $avatarUrl = $isBot ? null : ($message->avatar_url ?? User::avatarUrl($message));
                $isNewGroup = $isBot || $previousUserId === null || $previousUserId !== (int)$message->user_id;
                $showStatus = $isNewGroup
                    && !$isBot
                    && $isGroupChat
                    && ((int)$message->user_id !== (int)$currentUserId)
                    && (($latestClusterIndexByUser[(int)$message->user_id] ?? -1) === $index);
                $fullTimestamp = (string)($message->created_at ?? '');
                $earlierTimelineTimestamp = $previousTimelineTimestamp;
                $compactTimestamp = DisplayPreferences::formatTimelineTimestamp($fullTimestamp, $earlierTimelineTimestamp);
                $previousTimelineTimestamp = $fullTimestamp;
                $quotedContent = (string)($message->quoted_content ?? '');
                $quotedBotName = (string)($message->quoted_bot_name ?? '');
                $quotedUsername = $quotedBotName !== ''
                    ? $chatLocale->text('browser.bot_name', ['name' => $quotedBotName])
                    : (string)($message->quoted_username ?? '');
                $quotedUserNumber = (string)($message->quoted_user_number ?? '');
                $quotedMentionMap = $message->quote_mention_map ?? (object)[];
                $quotedDisplayContent = $renderStoredMentionsToPlain($quotedContent, $quotedMentionMap);
            ?>
            <div class="flex gap-3 <?= $isNewGroup ? 'mt-4' : 'mt-1' ?> group" data-message-id="<?= (int)$message->id ?>" data-message-user-id="<?= (int)$message->user_id ?>" data-message-created-at="<?= htmlspecialchars((string)$message->created_at, ENT_QUOTES, 'UTF-8') ?>" data-message-is-quoted="<?= !empty($message->is_quoted) ? '1' : '0' ?>" data-message-has-attachments="<?= !empty($message->has_attachments) ? '1' : '0' ?>" data-message-edited-at="<?= htmlspecialchars((string)($message->edited_at ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                <div class="w-10 shrink-0">
                    <?php if ($isNewGroup): ?>
                        <?php if ($isBot): ?>
                            <div class="w-10 h-10 rounded-full border border-zinc-700 bg-zinc-900 text-zinc-400 flex items-center justify-center mt-0.5" aria-hidden="true"><i class="fa-solid fa-robot"></i></div>
                        <?php elseif ($avatarUrl): ?>
                            <img src="<?= htmlspecialchars($avatarUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= $tr('ui.user_avatar', ['name' => $message->username]) ?>" class="w-10 h-10 rounded-full object-cover border border-zinc-700 mt-0.5">
                        <?php else: ?>
                            <div class="w-10 h-10 rounded-full border border-zinc-700 flex items-center justify-center font-semibold mt-0.5 <?= htmlspecialchars(User::avatarColorClasses($message->user_number), ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars(User::avatarInitial($message->username), ENT_QUOTES, 'UTF-8') ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
                <div class="min-w-0 flex-1">
                    <?php if ($isNewGroup): ?>
                        <div class="flex items-center gap-2 mb-0.5">
                            <?php if ($isBot): ?>
                                <span data-bot-badge class="shrink-0 rounded border border-zinc-700 bg-zinc-900 px-1 text-xs text-zinc-300"><?= $tr('browser.bot') ?></span>
                                <bdi class="min-w-0 break-words text-sm font-semibold leading-5 causette-accent"><?= htmlspecialchars($botName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></bdi>
                            <?php else: ?>
                                <a href="<?= htmlspecialchars(base_url('/u/' . User::formatUserNumber($message->user_number)), ENT_QUOTES, 'UTF-8') ?>" class="text-sm font-bold leading-5 inline-block causette-accent hover:text-emerald-300 hover:underline underline-offset-2"><?= htmlspecialchars($message->username, ENT_QUOTES, 'UTF-8') ?></a>
                            <?php endif; ?>
                            <?php if ($showStatus): ?>
                                <span class="presence-dot inline-block w-1.5 h-1.5 rounded-full <?= htmlspecialchars($message->effective_status_dot_class ?? 'bg-zinc-500', ENT_QUOTES, 'UTF-8') ?>" title="<?= $tr('ui.' . (User::normalizePresenceStatus($message->effective_status ?? null) ?? 'offline')) ?>"></span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                    <?php $mentionMapJson = json_encode((object)($message->mention_map ?? []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}'; ?>
                    <?php if ($quotedContent !== ''): ?>
                        <div class="mt-1.5 mb-2 p-2 rounded-lg border border-zinc-700 bg-zinc-900/70 text-sm">
                            <div class="text-zinc-400 text-xs mb-1">
                                <?php if ($quotedBotName === '' && $quotedUserNumber !== ''): ?>
                                    <a href="<?= htmlspecialchars(base_url('/u/' . User::formatUserNumber($quotedUserNumber)), ENT_QUOTES, 'UTF-8') ?>" class="hover:underline underline-offset-2"><?= $quotedUsername !== '' ? htmlspecialchars($quotedUsername, ENT_QUOTES, 'UTF-8') : $tr('chat.unknown_user') ?></a>
                                <?php else: ?>
                                    <?= $quotedUsername !== '' ? htmlspecialchars($quotedUsername, ENT_QUOTES, 'UTF-8') : $tr('chat.unknown_user') ?>
                                <?php endif; ?>
                            </div>
                            <div class="text-zinc-300 leading-5 truncate" title="<?= htmlspecialchars($quotedDisplayContent, ENT_QUOTES, 'UTF-8') ?>"><?= nl2br(htmlspecialchars($quotedDisplayContent, ENT_QUOTES, 'UTF-8')) ?></div>
                        </div>
                    <?php endif; ?>
                    <div class="message-body">
                        <div class="message-text text-zinc-200 js-message-content" data-raw-content="<?= htmlspecialchars($message->content, ENT_QUOTES, 'UTF-8') ?>" data-mention-map="<?= htmlspecialchars($mentionMapJson, ENT_QUOTES, 'UTF-8') ?>"><?= nl2br(htmlspecialchars($message->content, ENT_QUOTES, 'UTF-8')) ?></div>
                        <?php if (!$isReadOnlyPublicViewer): ?>
                            <div class="message-actions message-body-actions flex items-center gap-1 text-xs md:opacity-0 md:group-hover:opacity-100 md:pointer-events-none md:group-hover:pointer-events-auto md:transition-opacity md:duration-150 md:ease-out">
                                <?php if (!$viewingHistory): ?>
                                <button type="button" class="text-zinc-400 hover:text-zinc-300 js-quote-link" title="<?= $tr('ui.quote') ?>" aria-label="<?= $tr('ui.quote') ?>" data-quote-message-id="<?= (int)$message->id ?>" data-quote-username="<?= htmlspecialchars($isBot ? $chatLocale->text('browser.bot_name', ['name' => $botName]) : (string)$message->username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" data-quote-content="<?= htmlspecialchars((string)$message->content, ENT_QUOTES, 'UTF-8') ?>" data-quote-mention-map="<?= htmlspecialchars($mentionMapJson, ENT_QUOTES, 'UTF-8') ?>"><i class="fa-solid fa-reply" aria-hidden="true"></i></button>
                                <?php if (empty($message->is_quoted)): ?>
                                    <?php
                                        $canEditThis = false;
                                        if ((int)$message->user_id === (int)$currentUserId || $isCurrentUserAdmin) {
                                            if ($isPersonalChat || $isCurrentUserAdmin) {
                                                $canEditThis = true;
                                            } else {
                                                $ew = $groupEditWindow ?? 'never';
                                                if ($ew === 'forever') { $canEditThis = true; }
                                                elseif ($ew !== 'never' && (int)$ew > 0) { $canEditThis = (time() - strtotime($message->created_at)) <= (int)$ew; }
                                            }
                                        }
                                    ?>
                                    <?php if ($canEditThis): ?>
                                    <button type="button" class="text-zinc-400 hover:text-zinc-300 js-edit-link" title="<?= $tr('ui.edit') ?>" aria-label="<?= $tr('ui.edit') ?>" data-edit-message-id="<?= (int)$message->id ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i></button>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if (empty($message->is_quoted)): ?>
                                    <?php
                                        $canDeleteThis = false;
                                        if ((int)$message->user_id === (int)$currentUserId || $isCurrentUserAdmin) {
                                            if ($isPersonalChat || $isCurrentUserAdmin) {
                                                $canDeleteThis = true;
                                            } else {
                                                $dw = $groupDeleteWindow ?? 'never';
                                                if ($dw === 'forever') { $canDeleteThis = true; }
                                                elseif ($dw !== 'never' && (int)$dw > 0) { $canDeleteThis = (time() - strtotime($message->created_at)) <= (int)$dw; }
                                            }
                                        }
                                    ?>
                                    <?php if ($canDeleteThis): ?>
                                    <button type="button" class="text-zinc-400 hover:text-zinc-300 js-delete-link" title="<?= $tr('ui.delete') ?>" aria-label="<?= $tr('ui.delete') ?>" data-delete-message-id="<?= (int)$message->id ?>"><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <button type="button" class="text-zinc-400 hover:text-zinc-300 js-pin-link" title="<?= $chatLabel('pin') ?>" aria-label="<?= $chatLabel('pin') ?>" data-pin-message-id="<?= (int)$message->id ?>"><i class="fa-solid fa-thumbtack" aria-hidden="true"></i></button>
                                <button type="button" class="text-zinc-400 hover:text-zinc-300 js-react-link" title="<?= $tr('ui.react') ?>" aria-label="<?= $tr('ui.react') ?>" data-react-message-id="<?= (int)$message->id ?>"><i class="fa-solid fa-face-smile" aria-hidden="true"></i></button>
                                <?php endif; ?>
                                <?php $threadReplies = (int)($message->thread_replies ?? 0); ?>
                                <button type="button" class="message-thread-trigger text-zinc-400 hover:text-zinc-300" data-thread-id="<?= (int)$message->id ?>" title="<?= $tr('ui.thread_title') ?>" aria-label="<?= $tr($threadReplies ? 'ui.thread_reply_count' : 'ui.thread_title', ['count' => $threadReplies]) ?>" aria-haspopup="dialog"><i class="fa-regular fa-comments" aria-hidden="true"></i><?php if ($threadReplies): ?><span aria-hidden="true"><?= $threadReplies ?></span><?php endif; ?></button>
                                <button type="button" class="text-zinc-400 hover:text-zinc-300" data-app-action="toggle-saved-message" data-message-key="<?= (int)$message->id ?>" title="<?= $tr('browser.save_message') ?>" aria-label="<?= $tr('browser.save_message') ?>" aria-pressed="<?= isset($savedMessageLookup[$message->id]) ? 'true' : 'false' ?>"><i class="fa-bookmark <?= isset($savedMessageLookup[$message->id]) ? 'fa-solid' : 'fa-regular' ?>" aria-hidden="true"></i></button>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php
                        $canDeleteAttachmentThisMessage = false;
                        if (!$viewingHistory && ((int)$message->user_id === (int)$currentUserId || $isCurrentUserAdmin)) {
                            if ($isPersonalChat || $isCurrentUserAdmin) {
                                $canDeleteAttachmentThisMessage = true;
                            } else {
                                $dwAttachment = $groupDeleteWindow ?? 'never';
                                if ($dwAttachment === 'forever') {
                                    $canDeleteAttachmentThisMessage = true;
                                } elseif ($dwAttachment !== 'never' && (int)$dwAttachment > 0) {
                                    $canDeleteAttachmentThisMessage = (time() - strtotime($message->created_at)) <= (int)$dwAttachment;
                                }
                            }
                        }
                    ?>
                    <?php if (!empty($message->attachments) && is_array($message->attachments)): ?>
                        <div class="mt-3 flex flex-wrap gap-3">
                            <?php foreach ($message->attachments as $attachment): ?>
                                <?php
                                    $attachmentExt = (string)($attachment->file_extension ?? '');
                                    $attachmentCategory = Attachment::extensionCategory($attachmentExt);
                                    $attachmentUrl = htmlspecialchars($attachment->url ?? '', ENT_QUOTES, 'UTF-8');
                                    $attachmentName = htmlspecialchars($attachment->original_name ?? $chatLocale->text('browser.attachment_label'), ENT_QUOTES, 'UTF-8');
                                    $attachmentDownloadName = htmlspecialchars($attachment->original_name ?? (($attachment->file_name ?? '') . '.' . $attachmentExt), ENT_QUOTES, 'UTF-8');
                                    $attachmentIsDeleted = !empty($attachment->is_deleted);
                                    $attachmentCardClass = !$attachmentIsDeleted && $attachmentCategory === 'video'
                                        ? 'message-video-attachment bg-zinc-800/70 border border-zinc-700 rounded p-2'
                                        : 'w-44 bg-zinc-800/70 border border-zinc-700 rounded-xl p-2';
                                    $attachmentDeleteReason = strtolower((string)($attachment->delete_reason ?? 'manual'));
                                    $attachmentDeleteLabel = $chatLocale->text($attachmentDeleteReason === 'expired' ? 'browser.attachment_expired' : 'browser.attachment_deleted');
                                    $attachmentBytes = max(0, (int)$attachment->file_size);
                                    $useMegabytes = $attachmentBytes >= 1024 * 1024;
                                    $isFrench = $chatLocale->language() === 'fr';
                                    $size = number_format(
                                        $attachmentBytes / ($useMegabytes ? 1024 * 1024 : 1024),
                                        $attachmentBytes === 0 ? 0 : ($useMegabytes ? 2 : 1),
                                        $isFrench ? ',' : '.',
                                        $isFrench ? ' ' : ','
                                    );
                                    $attachmentSizeLabel = $chatLocale->text($useMegabytes ? 'browser.file_size_mb' : 'browser.file_size_kb', ['size' => $size]);
                                ?>
                                <div class="<?= $attachmentCardClass ?>">
                                    <?php if ($attachmentIsDeleted): ?>
                                        <div class="w-full h-24 rounded-lg border border-zinc-700 bg-zinc-900/70 flex flex-col items-center justify-center gap-1.5">
                                            <i class="fa-solid fa-file-circle-xmark text-2xl text-zinc-500"></i>
                                            <span class="text-xs text-zinc-400 text-center px-2"><?= htmlspecialchars($attachmentDeleteLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                        </div>
                                        <div class="mt-2 text-xs text-zinc-500 truncate" title="<?= $attachmentName ?>"><?= $attachmentName ?></div>
                                    <?php elseif ($attachmentCategory === 'image' || $attachmentCategory === 'video'): ?>
                                        <?php if ($attachmentCategory === 'video'): ?>
                                            <video controls playsinline preload="none" src="<?= $attachmentUrl ?>" aria-label="<?= $attachmentName ?>"></video>
                                        <?php else: ?>
                                        <button
                                            type="button"
                                            class="js-lightbox-trigger block w-full"
                                            data-image-url="<?= $attachmentUrl ?>"
                                            data-image-title="<?= $attachmentName ?>"
                                        >
                                            <?php if ($showImageThumbnails): ?>
                                            <img
                                                src="<?= $attachmentUrl ?>"
                                                alt="<?= $attachmentName ?>"
                                                title="<?= $attachmentName ?>"
                                                class="w-full h-24 object-cover rounded-lg border border-zinc-700"
                                                loading="lazy"
                                                decoding="async"
                                            >
                                            <?php else: ?>
                                                <span class="chat-image-filename"><i class="fa-regular fa-image" aria-hidden="true"></i><?= $attachmentName ?></span>
                                            <?php endif; ?>
                                        </button>
                                        <?php endif; ?>
                                        <div class="mt-2 text-xs text-zinc-400 flex items-center justify-between gap-2">
                                            <span><?= htmlspecialchars($attachmentSizeLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                            <div class="flex items-center gap-2">
                                                <?php if ($attachmentCategory === 'video'): ?>
                                                    <button type="button" class="message-video-width-toggle rounded border border-zinc-600 px-2 py-1 hover:bg-zinc-700" data-app-action="toggle-attachment-video-width" aria-pressed="false">
                                                        <?= $tr('browser.attachment_video_wide_view') ?>
                                                    </button>
                                                <?php endif; ?>
                                                <?php if ($canDeleteAttachmentThisMessage): ?>
                                                    <button type="button" class="text-red-300 hover:text-red-200 js-attachment-delete" data-attachment-id="<?= (int)$attachment->id ?>" title="<?= $tr('ui.delete_attachment') ?>" aria-label="<?= $tr('ui.delete_attachment') ?>">
                                                        <i class="fa-solid fa-trash"></i>
                                                    </button>
                                                <?php endif; ?>
                                                <a href="<?= $attachmentUrl ?>" download="<?= $attachmentDownloadName ?>" class="text-zinc-300 hover:text-zinc-100" title="<?= $tr('ui.download') ?>">
                                                    <i class="fa-solid fa-download"></i>
                                                </a>
                                            </div>
                                        </div>
                                    <?php else: ?>
                                        <a href="<?= $attachmentUrl ?>" download="<?= $attachmentDownloadName ?>" class="block w-full">
                                            <div class="w-full h-24 rounded-lg border border-zinc-700 bg-zinc-800 flex flex-col items-center justify-center gap-1.5">
                                                <i class="fa-solid fa-file text-2xl text-zinc-400"></i>
                                                <span class="text-xs font-semibold text-zinc-300 uppercase">.<?= htmlspecialchars($attachmentExt, ENT_QUOTES, 'UTF-8') ?></span>
                                            </div>
                                        </a>
                                        <div class="mt-2 text-xs text-zinc-400 flex items-center justify-between gap-2">
                                            <span class="truncate" title="<?= $attachmentName ?>"><?= $attachmentName ?></span>
                                            <div class="flex items-center gap-2 shrink-0">
                                                <?php if ($canDeleteAttachmentThisMessage): ?>
                                                    <button type="button" class="text-red-300 hover:text-red-200 js-attachment-delete" data-attachment-id="<?= (int)$attachment->id ?>" title="<?= $tr('ui.delete_attachment') ?>" aria-label="<?= $tr('ui.delete_attachment') ?>">
                                                        <i class="fa-solid fa-trash"></i>
                                                    </button>
                                                <?php endif; ?>
                                                <a href="<?= $attachmentUrl ?>" download="<?= $attachmentDownloadName ?>" class="text-zinc-300 hover:text-zinc-100" title="<?= $tr('ui.download') ?>">
                                                    <i class="fa-solid fa-download"></i>
                                                </a>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <div class="relative">
                        <div class="hidden js-reaction-picker mb-2" data-reaction-picker-for="<?= (int)$message->id ?>"></div>

                        <div class="message-meta text-xs flex items-center gap-3">
                            <span class="text-zinc-500" data-timeline-time data-utc="<?= htmlspecialchars($fullTimestamp, ENT_QUOTES, 'UTF-8') ?>" data-previous-utc="<?= htmlspecialchars($earlierTimelineTimestamp, ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($fullTimestamp, ENT_QUOTES, 'UTF-8') ?>"<?= $compactTimestamp === '' ? ' hidden' : '' ?>><?= htmlspecialchars($compactTimestamp, ENT_QUOTES, 'UTF-8') ?></span>
                            <?php if (!empty($message->edited_at)): ?>
                                <span class="text-zinc-500 italic"><?= $tr('ui.edited') ?></span>
                            <?php endif; ?>
                            <?php $messageReactions = is_array($message->reactions ?? null) ? $message->reactions : []; ?>
                            <?php if (!empty($messageReactions)): ?>
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <?php foreach ($messageReactions as $reaction): ?>
                                        <?php
                                            $reactionCode = strtoupper((string)($reaction->reaction_code ?? ''));
                                            $reactionCount = (int)($reaction->count ?? 0);
                                            $reactionUsers = is_array($reaction->users ?? null) ? $reaction->users : [];
                                            $reactionTitlePrefix = $reactionCodeToLabel[$reactionCode] ?? 'Reaction';
                                            $reactionTitleUsers = !empty($reactionUsers) ? implode(', ', $reactionUsers) : $chatLocale->text('ui.reaction_no_users');
                                            $reactionTitle = $reactionTitlePrefix . ': ' . $reactionTitleUsers;
                                            $emojiPath = \Causette\Chat\ReactionCatalog::imagePath($reactionCode);
                                            $reactedByCurrentUser = !empty($reaction->reacted_by_current_user);
                                        ?>
                                        <?php if ($reactionCount > 0): ?>
                                            <button type="button" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border text-[12px] js-reaction-badge <?= $reactedByCurrentUser ? 'bg-zinc-700 border-zinc-500 text-zinc-100' : 'bg-zinc-800 border-zinc-700 text-zinc-300 hover:bg-zinc-700' ?>" data-reaction-message-id="<?= (int)$message->id ?>" data-reaction-code="<?= htmlspecialchars($reactionCode, ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($reactionTitle, ENT_QUOTES, 'UTF-8') ?>">
                                                <?php if ($emojiPath !== ''): ?>
                                                    <img src="<?= htmlspecialchars(base_url($emojiPath), ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($reactionTitlePrefix, ENT_QUOTES, 'UTF-8') ?>" class="w-6 h-6" loading="lazy" decoding="async">
                                                <?php else: ?>
                                                    <span><?= htmlspecialchars($reactionTitlePrefix, ENT_QUOTES, 'UTF-8') ?></span>
                                                <?php endif; ?>
                                                <span><?= $reactionCount ?></span>
                                            </button>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php $previousUserId = $isBot ? null : (int)$message->user_id; $previousWasSystemEvent = false; ?>
        <?php endforeach; ?>
    </div>
    <div id="typing-indicator" class="px-6 pb-2 text-sm text-zinc-400 min-h-6 hidden" aria-live="polite"></div>
    <?php if (!$isReadOnlyPublicViewer && !$viewingHistory): ?>
    <form id="message-form" class="p-6 border-t border-zinc-800 flex gap-4 relative">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" id="quoted-message-id" value="">
        <div id="quote-preview" class="hidden absolute left-6 right-6 bottom-[calc(100%+0.75rem)] bg-zinc-900 border border-zinc-700 rounded-2xl p-3 z-20">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <div class="text-xs text-zinc-400"><?= $tr('ui.replying_to') ?> <span id="quote-preview-username" class="text-zinc-300"></span></div>
                    <div id="quote-preview-content" class="text-sm text-zinc-300 truncate"></div>
                </div>
                <button type="button" id="quote-preview-cancel" class="text-zinc-400 hover:text-zinc-300" aria-label="<?= $tr('ui.clear_quote') ?>">
                    <i class="fa-solid fa-xmark"></i>
                </button>
            </div>
        </div>
        <div id="message-composer-controls" class="w-full flex flex-wrap sm:flex-nowrap items-stretch gap-3 sm:gap-4 <?= $canSendMessages ? '' : 'hidden' ?>">
            <?php if ($attachmentsEnabled): ?>
            <button type="button" id="attachments-toggle" class="order-2 sm:order-1 w-[calc((100%-1.5rem)/3)] sm:w-14 rounded-3xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 min-h-12" aria-label="<?= $tr('ui.open_attachments_menu') ?>" aria-expanded="false" aria-controls="attachments-drawer">
                <i class="fa-solid fa-paperclip"></i>
            </button>
            <?php endif; ?>
            <button type="button" id="emoji-toggle" class="order-2 sm:order-2 w-[calc((100%-1.5rem)/3)] sm:w-14 rounded-3xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 min-h-12" aria-label="<?= $tr('ui.open_emoji_picker') ?>" aria-expanded="false" aria-controls="emoji-drawer">
                <i class="fa-regular fa-face-smile"></i>
            </button>
            <input type="text" id="message-input" maxlength="16384" class="order-1 sm:order-3 w-full sm:flex-1 bg-zinc-800 border border-zinc-700 rounded-3xl px-6 py-4" aria-label="<?= $tr('ui.message') ?>" placeholder="<?= $tr('ui.message') ?>">
            <button type="submit" class="order-2 sm:order-4 w-[calc((100%-1.5rem)/3)] sm:w-auto bg-emerald-600 px-10 rounded-3xl min-h-12"><span class="message-send-icon hidden" aria-hidden="true"><i class="fa-solid fa-paper-plane"></i></span><span class="message-send-label"><?= $tr('ui.send') ?></span></button>
        </div>
        <div id="message-disabled-notice" class="w-full bg-zinc-900 border border-zinc-700 rounded-2xl px-4 py-3 text-sm text-amber-300 <?= $canSendMessages ? 'hidden' : '' ?>"><?= htmlspecialchars($messageDisabledNoticeText, ENT_QUOTES, 'UTF-8') ?></div>
        <p id="message-send-error" role="alert" class="hidden w-full text-sm text-red-300"></p>
        <div id="draft-sync-notice" class="hidden w-full text-sm text-amber-300">
            <div role="status">
                <span data-draft-error class="hidden"><?= $tr('ui.draft_sync_error') ?></span>
                <span data-draft-conflict class="hidden"><?= $tr('ui.draft_sync_conflict') ?></span>
                <span data-draft-account-changed class="hidden"><?= $tr('ui.draft_sync_account_changed') ?></span>
            </div>
            <button type="button" id="draft-sync-retry" class="underline">
                <span data-draft-retry-label><?= $tr('ui.draft_sync_retry') ?></span>
                <span data-draft-replace-label class="hidden"><?= $tr('ui.draft_sync_keep_here') ?></span>
            </button>
            <button type="button" id="draft-sync-use-remote" class="hidden underline ml-3"><?= $tr('ui.draft_sync_use_remote') ?></button>
            <button type="button" data-draft-reload data-app-action="reload-page" class="hidden underline"><?= $tr('ui.draft_sync_reload') ?></button>
        </div>
        <div id="emoji-drawer" class="hidden sm:absolute sm:left-6 sm:bottom-[calc(100%+0.75rem)] sm:w-[32rem] sm:max-w-[calc(100%-3rem)] sm:rounded-2xl sm:shadow-2xl fixed inset-0 sm:inset-auto z-50 sm:z-30 bg-zinc-900 sm:border sm:border-zinc-700 p-4 flex flex-col">
            <div class="flex items-center justify-between mb-3 sm:hidden">
                <h3 class="text-sm font-medium text-zinc-300"><?= $tr('ui.emoji') ?></h3>
                <button type="button" id="emoji-drawer-close" class="text-zinc-400 hover:text-zinc-200 w-10 h-10 flex items-center justify-center" aria-label="<?= $tr('ui.close_emoji_picker') ?>">
                    <i class="fa-solid fa-xmark text-lg"></i>
                </button>
            </div>
            <div class="flex gap-3 items-start flex-1 min-h-0">
                <div class="flex-1 min-w-0 flex flex-col min-h-0">
                    <input type="text" id="emoji-search" class="w-full bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-2 text-sm mb-3" placeholder="<?= $tr('ui.search_emoji_type_char_or_code') ?>">
                    <div id="emoji-grid" class="grid grid-cols-6 justify-start gap-3 sm:max-h-72 flex-1 overflow-y-auto pr-1"></div>
                </div>
                <div id="emoji-preview" class="hidden sm:flex w-20 flex-shrink-0 flex-col items-center gap-2 pt-10">
                    <img id="emoji-preview-img" src="" alt="<?= $tr('ui.emoji_preview') ?>" class="w-14 h-14 hidden">
                    <div id="emoji-preview-label" class="text-xs text-zinc-400 text-center leading-tight break-words w-full hidden"></div>
                </div>
            </div>
        </div>
        <?php if ($attachmentsEnabled): ?>
        <div id="attachments-drawer" class="hidden absolute left-6 right-6 bottom-[calc(100%+0.75rem)] bg-zinc-900 border border-zinc-700 rounded-md shadow-2xl p-4 z-30">
            <div class="flex items-center justify-between gap-3 mb-3">
                <div class="text-sm text-zinc-300"><?= $tr('ui.attachment_types_and_limit', ['types' => $attachmentAcceptedTypes, 'size' => (int)$attachmentMaxSizeMb]) ?></div>
                <input type="file" id="attachments-file-input" class="hidden" accept="<?= htmlspecialchars($attachmentFileInputAccept, ENT_QUOTES, 'UTF-8') ?>" data-max-count="<?= AttachmentBudget::pendingLimit() ?>" multiple>
                <button type="button" id="attachments-select-button" class="bg-zinc-800 hover:bg-zinc-700 border border-zinc-600 rounded-lg px-3 py-1.5 text-xs"><?= $tr('ui.select_files') ?></button>
            </div>
            <div id="attachments-empty" class="text-sm text-zinc-400 border border-dashed border-zinc-700 rounded-xl px-4 py-6 text-center"><?= $tr('ui.no_attachments_yet_click_select_files') ?></div>
            <div id="attachments-list" class="hidden grid grid-cols-2 md:grid-cols-4 gap-3"></div>
            <div id="attachment-upload-progress" class="hidden mt-2 text-sm text-zinc-300">
                <div class="flex items-center gap-2">
                    <span id="attachment-processing-art" class="hidden" aria-hidden="true"></span>
                    <p id="attachment-upload-status" role="status"></p>
                </div>
                <progress id="attachment-upload-meter" class="upload-meter" max="100" aria-label="<?= $tr('browser.attachment_uploading') ?>"></progress>
            </div>
            <p id="attachment-upload-error" role="alert" class="hidden mt-2 text-sm text-red-300"></p>
        </div>
        <?php endif; ?>
    </form>
    <?php endif; ?>
</div>
<?php endif; ?>

<script data-page-script nonce="<?= \Causette\Security\ContentSecurityPolicy::nonce() ?>">
    window.CAUSETTE_CHAT_I18N = <?= HtmlJson::encode(['language' => $chatLocale->language(), 'labels' => $chatLocale->catalog('chat')]) ?>;
    window.CAUSETTE_POLL_LIMITS = <?= HtmlJson::encode(['minOptions' => PollDraft::MIN_OPTIONS, 'maxOptions' => PollDraft::MAX_OPTIONS, 'maxHours' => PollDraft::MAX_HOURS, 'maxDays' => PollDraft::MAX_DAYS]) ?>;
    window.PENDING_ATTACHMENTS = <?= HtmlJson::encode($pendingAttachments ?? []) ?>;
    window.CAUSETTE_ATTACHMENT_EXPIRY_OPTIONS = <?= HtmlJson::encode(Attachment::expiryOptions()) ?>;
    window.INITIAL_PINNED_MESSAGE = <?= HtmlJson::encode($pinnedMessage) ?>;
    window.CAUSETTE_SAVED_MESSAGES = <?= HtmlJson::encode($savedMessageIds) ?>;
    window.INITIAL_ACTIVE_POLL = <?= HtmlJson::encode($activePoll) ?>;
</script>

<div id="pin-replace-modal" class="hidden fixed inset-0 bg-black/70 z-50 p-4 md:p-6" aria-hidden="true">
    <div class="h-full w-full flex items-center justify-center">
        <div class="w-full max-w-md bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="pin-replace-modal-title">
            <h2 id="pin-replace-modal-title" class="text-lg font-semibold text-zinc-100"><?= $chatLabel('replace_pin') ?></h2>
            <p id="pin-replace-modal-description" class="mt-2 text-sm text-zinc-400"><?= $chatLabel('replace_pin_help') ?></p>
            <form id="pin-replace-form" class="mt-4">
                <div class="flex items-center justify-end gap-3">
                    <button type="button" id="pin-replace-cancel" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-200"><?= $chatLabel('cancel') ?></button>
                    <button type="submit" id="pin-replace-submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white"><?= $chatLabel('replace') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($isGroupChat): ?>
<div id="add-user-modal" class="hidden fixed inset-0 bg-black/70 z-50 p-4 md:p-6" aria-hidden="true">
    <div class="h-full w-full flex items-center justify-center">
        <div class="w-full max-w-md bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="add-user-modal-title">
            <h2 id="add-user-modal-title" class="text-lg font-semibold text-zinc-100"><?= $tr('ui.add_user_to_group') ?></h2>
            <p class="mt-2 text-sm text-zinc-400"><?= $tr('ui.enter_the_username_you_want_to') ?></p>
            <form id="add-user-form" class="mt-4 space-y-4">
                <label for="add-user-input" class="block text-sm text-zinc-300"><?= $tr('ui.username') ?></label>
                <div class="relative">
                    <input type="text" id="add-user-input" class="w-full bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-2.5 text-zinc-100" placeholder="<?= $tr('ui.enter_username') ?>" autocomplete="off" required>
                    <div id="add-user-typeahead" class="hidden absolute z-20 mt-2 w-full bg-zinc-900 border border-zinc-700 rounded-xl overflow-hidden"></div>
                </div>
                <div class="flex items-center justify-end gap-3">
                    <button type="button" id="add-user-cancel" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-200"><?= $tr('ui.cancel') ?></button>
                    <button type="submit" id="add-user-submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white"><?= $tr('ui.add_user_2') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<div id="rename-chat-modal" class="hidden fixed inset-0 bg-black/70 z-50 p-4 md:p-6" aria-hidden="true">
    <div class="h-full w-full flex items-center justify-center">
        <div class="w-full max-w-md bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="rename-chat-modal-title">
            <h2 id="rename-chat-modal-title" class="text-lg font-semibold text-zinc-100"><?= $tr('ui.would_you_like_to_name_this') ?></h2>
            <form id="rename-chat-form" class="mt-4 space-y-4">
                <label for="rename-chat-input" class="block text-sm text-zinc-300"><?= $tr('ui.chat_name') ?></label>
                <input type="text" id="rename-chat-input" class="w-full bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-2.5 text-zinc-100" placeholder="<?= $tr('ui.enter_chat_name') ?>">
                <div class="flex items-center justify-end gap-3">
                    <button type="button" id="rename-chat-cancel" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-200"><?= $tr('ui.cancel') ?></button>
                    <button type="submit" id="rename-chat-submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white"><?= $tr('ui.save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<div id="create-poll-modal" class="chat-form-overlay hidden fixed inset-0 bg-black/70 z-50 p-4 md:p-6" aria-hidden="true">
    <div class="h-full w-full flex items-center justify-center">
        <div class="w-full max-w-md max-h-full overflow-y-auto bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="create-poll-modal-title">
            <h2 id="create-poll-modal-title" class="text-lg font-semibold text-zinc-100"><?= $chatLabel('create_poll') ?></h2>
            <form id="create-poll-form" class="mt-4 space-y-4">
                <div>
                    <label for="create-poll-question" class="block text-sm text-zinc-300 mb-1"><?= $chatLabel('poll_question_label') ?></label>
                    <input type="text" id="create-poll-question" name="question" maxlength="<?= PollDraft::MAX_TEXT_LENGTH ?>" class="w-full bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-2.5 text-zinc-100" required>
                </div>
                <fieldset class="space-y-2">
                    <legend class="text-sm text-zinc-300 mb-1"><?= $chatLabel('poll_options') ?></legend>
                    <div id="create-poll-options" class="space-y-2"></div>
                    <template id="create-poll-option-template">
                        <div data-poll-option-row>
                            <label class="block text-sm text-zinc-300 mb-1"></label>
                            <div class="flex items-center gap-2">
                                <input type="text" name="option" maxlength="<?= PollDraft::MAX_TEXT_LENGTH ?>" class="w-full min-w-0 bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-2.5 text-zinc-100" required>
                                <button type="button" data-remove-poll-option class="px-3 py-2 rounded-xl bg-zinc-800 hover:bg-zinc-700 border border-zinc-700 text-sm text-zinc-200 disabled:opacity-50"><?= $chatLabel('remove_option') ?></button>
                            </div>
                        </div>
                    </template>
                    <button type="button" id="create-poll-add-option" class="px-3 py-2 rounded-xl bg-zinc-800 hover:bg-zinc-700 border border-zinc-700 text-sm text-zinc-200 disabled:opacity-50"><?= $chatLabel('add_option') ?></button>
                </fieldset>
                <div class="grid grid-cols-2 gap-3">
                    <div>
                        <label for="create-poll-duration" class="block text-sm text-zinc-300 mb-1"><?= $chatLabel('expiry') ?></label>
                        <input type="number" id="create-poll-duration" name="duration" value="<?= PollDraft::DEFAULT_HOURS ?>" min="1" max="<?= PollDraft::MAX_HOURS ?>" step="1" required
                               class="w-full bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-2.5 text-zinc-100">
                    </div>
                    <div>
                        <label for="create-poll-duration-unit" class="block text-sm text-zinc-300 mb-1"><?= $chatLabel('duration_unit') ?></label>
                        <select id="create-poll-duration-unit" name="duration_unit" class="w-full bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-2.5 text-zinc-100">
                            <option value="h"><?= $chatLabel('duration_hours') ?></option>
                            <option value="d"><?= $chatLabel('duration_days') ?></option>
                        </select>
                    </div>
                </div>
                <div class="flex items-center justify-end gap-3">
                    <button type="button" id="create-poll-cancel" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-200"><?= $chatLabel('cancel') ?></button>
                    <button type="submit" id="create-poll-submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white"><?= $chatLabel('create') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<div id="leave-group-modal" class="hidden fixed inset-0 bg-black/70 z-50 p-4 md:p-6" aria-hidden="true">
    <div class="h-full w-full flex items-center justify-center">
        <div class="w-full max-w-md bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="leave-group-modal-title">
            <h2 id="leave-group-modal-title" class="text-lg font-semibold text-zinc-100"><?= $tr('ui.leave_group_2') ?></h2>
            <p class="mt-2 text-sm text-zinc-400" id="leave-group-modal-description"><?= $tr('ui.are_you_sure_you_want_to') ?></p>

            <form id="leave-group-form" class="mt-4 space-y-4">
                <div id="leave-group-owner-transfer" class="hidden">
                    <label for="leave-group-new-owner" class="block text-sm text-zinc-300 mb-1"><?= $tr('ui.select_new_owner') ?></label>
                    <select id="leave-group-new-owner" class="w-full bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-2.5 text-zinc-100">
                        <option value=""><?= $tr('ui.select_member') ?></option>
                    </select>
                    <p class="mt-2 text-xs text-zinc-500"><?= $tr('ui.you_must_transfer_ownership_before_leaving') ?></p>
                </div>

                <div class="flex items-center justify-end gap-3">
                    <button type="button" id="leave-group-cancel" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-200"><?= $tr('ui.cancel') ?></button>
                    <button type="submit" id="leave-group-submit" class="px-4 py-2 rounded-xl bg-red-700 hover:bg-red-600 text-white"><?= $tr('ui.leave_group') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<div id="delete-group-modal" class="hidden fixed inset-0 bg-black/70 z-50 p-4 md:p-6" aria-hidden="true">
    <div class="h-full w-full flex items-center justify-center">
        <div class="w-full max-w-md bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="delete-group-modal-title">
            <h2 id="delete-group-modal-title" class="text-lg font-semibold text-zinc-100"><?= $tr('ui.delete_group_2') ?></h2>
            <p class="mt-2 text-sm text-zinc-400"><?= $tr('ui.are_you_sure_you_wish_to') ?></p>
            <form id="delete-group-form" class="mt-4">
                <div class="flex items-center justify-end gap-3">
                    <button type="button" id="delete-group-cancel" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-200"><?= $tr('ui.cancel') ?></button>
                    <button type="submit" id="delete-group-submit" class="px-4 py-2 rounded-xl bg-red-700 hover:bg-red-600 text-white"><?= $tr('ui.delete_group') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<div id="take-ownership-modal" class="hidden fixed inset-0 bg-black/70 z-50 p-4 md:p-6" aria-hidden="true">
    <div class="h-full w-full flex items-center justify-center">
        <div class="w-full max-w-md bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="take-ownership-modal-title">
            <h2 id="take-ownership-modal-title" class="text-lg font-semibold text-zinc-100"><?= $tr('ui.take_ownership_2') ?></h2>
            <p class="mt-2 text-sm text-zinc-400"><?= $tr('ui.are_you_sure_you_want_to_2') ?></p>
            <form id="take-ownership-form" class="mt-4">
                <div class="flex items-center justify-end gap-3">
                    <button type="button" id="take-ownership-cancel" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-200"><?= $tr('ui.cancel') ?></button>
                    <button type="submit" id="take-ownership-submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white"><?= $tr('ui.take_ownership') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($canManageGroupSettings): ?>
<div id="message-settings-modal" class="chat-form-overlay hidden fixed inset-0 bg-black/70 z-50 p-4 md:p-6" aria-hidden="true">
    <div class="h-full w-full flex items-center justify-center">
        <div class="w-full max-w-md max-h-full overflow-y-auto bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="message-settings-modal-title">
            <h2 id="message-settings-modal-title" class="text-lg font-semibold text-zinc-100"><?= $tr('ui.group_settings') ?></h2>
            <p class="mt-2 text-sm text-zinc-400"><?= $tr('ui.manage_group_access_and_message_permissions') ?></p>
            <form id="message-settings-form" class="mt-4 space-y-4">
                <div class="text-xs uppercase tracking-wide text-zinc-400"><?= $tr('ui.group') ?></div>
                <div>
                    <label for="group-settings-visibility" class="block text-sm text-zinc-300 mb-1"><?= $tr('ui.non_member_visibility') ?></label>
                    <select id="group-settings-visibility" class="w-full bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-2.5 text-zinc-100">
                        <option value="none"><?= $tr('ui.group_visibility_private') ?></option>
                        <option value="requestable"><?= $tr('ui.requestable') ?></option>
                        <option value="public"><?= $tr('ui.public') ?></option>
                    </select>
                </div>
                <div class="text-xs uppercase tracking-wide text-zinc-400 pt-1"><?= $tr('ui.messages') ?></div>
                <div>
                    <label for="message-settings-edit-window" class="block text-sm text-zinc-300 mb-1"><?= $tr('ui.edit_messages') ?></label>
                    <select id="message-settings-edit-window" class="w-full bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-2.5 text-zinc-100">
                        <option value="never"><?= $tr('ui.never') ?></option>
                        <option value="600"><?= $tr('ui.for_10_minutes') ?></option>
                        <option value="3600"><?= $tr('ui.for_1_hour') ?></option>
                        <option value="86400"><?= $tr('ui.for_1_day') ?></option>
                        <option value="forever"><?= $tr('ui.forever') ?></option>
                    </select>
                </div>
                <div>
                    <label for="message-settings-delete-window" class="block text-sm text-zinc-300 mb-1"><?= $tr('ui.delete_messages') ?></label>
                    <select id="message-settings-delete-window" class="w-full bg-zinc-800 border border-zinc-700 rounded-xl px-4 py-2.5 text-zinc-100">
                        <option value="never"><?= $tr('ui.never') ?></option>
                        <option value="600"><?= $tr('ui.for_10_minutes') ?></option>
                        <option value="3600"><?= $tr('ui.for_1_hour') ?></option>
                        <option value="86400"><?= $tr('ui.for_1_day') ?></option>
                        <option value="forever"><?= $tr('ui.forever') ?></option>
                    </select>
                </div>
                <div class="flex items-center justify-end gap-3">
                    <button type="button" id="message-settings-cancel" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-200"><?= $tr('ui.cancel') ?></button>
                    <button type="submit" id="message-settings-submit" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white"><?= $tr('ui.save') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php endif; ?>

<div id="delete-message-modal" class="hidden fixed inset-0 bg-black/70 z-50 p-4 md:p-6" aria-hidden="true">
    <div class="h-full w-full flex items-center justify-center">
        <div class="w-full max-w-md bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="delete-message-modal-title">
            <h2 id="delete-message-modal-title" class="text-lg font-semibold text-zinc-100"><?= $tr('ui.delete_message') ?></h2>
            <p class="mt-2 text-sm text-zinc-400"><?= $tr('ui.are_you_sure_you_want_to_3') ?></p>
            <form id="delete-message-form" class="mt-4">
                <input type="hidden" id="delete-message-id" value="">
                <div class="flex items-center justify-end gap-3">
                    <button type="button" id="delete-message-cancel" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-200"><?= $tr('ui.cancel') ?></button>
                    <button type="submit" id="delete-message-submit" class="px-4 py-2 rounded-xl bg-red-700 hover:bg-red-600 text-white"><?= $tr('ui.delete') ?></button>
                </div>
            </form>
        </div>
    </div>
</div>

<div id="attachment-lightbox" class="hidden fixed inset-0 bg-black/90 z-50 p-6">
    <button type="button" id="attachment-lightbox-close" class="absolute top-5 right-5 text-zinc-200 hover:text-white text-2xl" aria-label="<?= $tr('ui.close_image_preview') ?>">
        <i class="fa-solid fa-xmark"></i>
    </button>
    <div class="h-full w-full flex items-center justify-center">
        <img id="attachment-lightbox-image" src="" alt="<?= $tr('ui.attachment_preview') ?>" class="max-h-full max-w-full rounded-xl border border-zinc-700">
    </div>
</div>
