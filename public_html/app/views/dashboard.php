<?php
$locale = \Causette\Localization\Locale::current();
$tr = $locale->html(...);
?>
<div class="dashboard-page p-8 overflow-auto">
    <?php $inviteReferralPromptData = is_array($inviteReferralPrompt ?? null) ? $inviteReferralPrompt : null; ?>

    <?php if ($inviteReferralPromptData): ?>
        <div
            id="invite-referral-modal"
            class="hidden fixed inset-0 bg-black/70 z-50 p-4 md:p-6"
            aria-hidden="true"
            data-referrer-id="<?= (int)$inviteReferralPromptData['user_id'] ?>"
            data-referrer-username="<?= htmlspecialchars((string)$inviteReferralPromptData['username'], ENT_QUOTES, 'UTF-8') ?>"
            data-referrer-user-number="<?= htmlspecialchars((string)$inviteReferralPromptData['user_number'], ENT_QUOTES, 'UTF-8') ?>"
            data-auto-open="1"
        >
            <div class="h-full w-full flex items-center justify-center">
                <div class="w-full max-w-md bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="invite-referral-modal-title">
                    <h2 id="invite-referral-modal-title" class="text-lg font-semibold text-zinc-100"><?= $tr('ui.invite_referred_by', ['name' => $inviteReferralPromptData['username']]) ?></h2>
                    <p class="mt-2 text-sm text-zinc-400"><?= $tr('ui.would_you_like_to_send_them') ?></p>
                    <div class="mt-5 flex items-center justify-end gap-3">
                        <button type="button" id="invite-referral-modal-skip" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-200"><?= $tr('ui.not_now') ?></button>
                        <button type="button" id="invite-referral-modal-send" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white"><?= $tr('ui.send_request') ?></button>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="mb-6 flex flex-col items-start gap-3 md:flex-row md:items-center md:justify-between">
        <h1 class="text-3xl font-bold"><?= $tr('ui.dashboard') ?></h1>
        <div class="flex flex-wrap items-center gap-2 w-full md:w-auto">
            <a href="<?= htmlspecialchars(base_url('/search'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-zinc-700 text-zinc-300 hover:bg-zinc-800 transition">
                <i class="fa fa-magnifying-glass text-xs"></i>
                <?= $tr('ui.search') ?>
            </a>
            <a href="<?= htmlspecialchars(base_url('/settings'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-zinc-700 text-zinc-300 hover:bg-zinc-800 transition">
                    <i class="fa-solid fa-cog text-xs"></i>
                    <?= $tr('ui.settings') ?>
                </a>
        </div>
    </div>

    <?php
        $dashboardAnnouncement = trim((string)($announcementMessage ?? ''));
        $defaultAnnouncement = \Causette\Localization\Locale::resolve('en')->text('ui.default_site_announcement');
        if ($dashboardAnnouncement === $defaultAnnouncement) {
            $dashboardAnnouncement = $locale->text('ui.default_site_announcement');
        }
        $dashboardAnnouncementStyle = trim((string)($announcementStyle ?? 'orange'));
        $announcementClassMap = [
            'orange' => [
                'container' => 'border-amber-700 bg-amber-950/60',
                'heading' => 'text-amber-300',
                'body' => 'text-amber-200',
                'link' => 'text-amber-300 hover:text-amber-200',
            ],
            'green' => [
                'container' => 'border-green-700 bg-green-950/50',
                'heading' => 'text-green-300',
                'body' => 'text-green-200',
                'link' => 'text-green-300 hover:text-green-200',
            ],
            'blue' => [
                'container' => 'border-blue-700 bg-blue-950/50',
                'heading' => 'text-blue-300',
                'body' => 'text-blue-200',
                'link' => 'text-blue-300 hover:text-blue-200',
            ],
        ];
        if (!isset($announcementClassMap[$dashboardAnnouncementStyle])) {
            $dashboardAnnouncementStyle = 'orange';
        }
        $announcementClasses = $announcementClassMap[$dashboardAnnouncementStyle];
    ?>
    <?php if ($dashboardAnnouncement !== ''): ?>
        <div class="mb-6 rounded-xl border px-5 py-4 <?= htmlspecialchars($announcementClasses['container'], ENT_QUOTES, 'UTF-8') ?>">
            <p class="text-sm font-semibold mb-1 <?= htmlspecialchars($announcementClasses['heading'], ENT_QUOTES, 'UTF-8') ?>"><?= $tr('ui.announcement') ?></p>
            <p class="text-sm whitespace-pre-wrap break-words <?= htmlspecialchars($announcementClasses['body'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($dashboardAnnouncement, ENT_QUOTES, 'UTF-8') ?></p>
            <?php if (strtolower((string)(Auth::user()->role ?? '')) === 'admin'): ?>
                <a href="<?= htmlspecialchars(base_url('/settings'), ENT_QUOTES, 'UTF-8') ?>" class="mt-3 inline-flex items-center gap-2 text-xs transition <?= htmlspecialchars($announcementClasses['link'], ENT_QUOTES, 'UTF-8') ?>">
                    <?= $tr('ui.manage_announcement') ?> <i class="fa fa-arrow-right text-[10px]"></i>
                </a>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <section class="mb-8">
    <h2 class="text-xl font-semibold text-zinc-300 mb-4"><?= $tr('ui.friends') ?></h2>

    <?php
        $toastMessage = '';
        $toastKind = 'error';
        $flashError = flash_get('error');
        $flashSuccess = flash_get('success');
        if ($flashError === 'invalid_chat') {
            $toastMessage = $locale->text('feedback.chat_not_found');
        } elseif ($flashError === 'user_not_found') {
            $toastMessage = $locale->text('feedback.user_not_found');
        } elseif ($flashSuccess === 'update_complete') {
            $toastMessage = $locale->text('feedback.update_complete');
            $toastKind = 'success';
        }
    ?>
    <?php if ($toastMessage !== ''): ?>
        <div id="page-toast" data-toast-message="<?= htmlspecialchars($toastMessage, ENT_QUOTES, 'UTF-8') ?>" data-toast-kind="<?= htmlspecialchars($toastKind, ENT_QUOTES, 'UTF-8') ?>" class="hidden" aria-hidden="true"></div>
    <?php endif; ?>

    <?php
        $tab = $selectedTab ?? 'all';
        $requestsTab = $selectedRequestsTab ?? 'incoming';
        $friendList = $visibleFriends ?? $friends ?? [];
        $incomingRequestCount = (int)($incomingRequestCount ?? count($pendingIncoming ?? []));
        $tabClass = static function($isActive) {
            return $isActive
                ? 'bg-emerald-600 text-white border-emerald-500'
                : 'bg-zinc-900 text-zinc-300 border-zinc-700 hover:bg-zinc-800';
        };
    ?>

    <div class="flex flex-wrap items-center gap-3 mb-4">
        <a href="<?= htmlspecialchars(base_url('/?tab=all'), ENT_QUOTES, 'UTF-8') ?>" class="px-5 py-2.5 rounded-xl border transition <?= htmlspecialchars($tabClass($tab === 'all'), ENT_QUOTES, 'UTF-8') ?>"><?= $tr('ui.all') ?></a>
        <a href="<?= htmlspecialchars(base_url('/?tab=favorites'), ENT_QUOTES, 'UTF-8') ?>" class="px-5 py-2.5 rounded-xl border transition <?= htmlspecialchars($tabClass($tab === 'favorites'), ENT_QUOTES, 'UTF-8') ?>"><?= $tr('ui.favorites') ?></a>
        <a href="<?= htmlspecialchars(base_url('/?tab=online'), ENT_QUOTES, 'UTF-8') ?>" class="px-5 py-2.5 rounded-xl border transition <?= htmlspecialchars($tabClass($tab === 'online'), ENT_QUOTES, 'UTF-8') ?>"><?= $tr('ui.online') ?></a>
        <a href="<?= htmlspecialchars(base_url('/?tab=requests'), ENT_QUOTES, 'UTF-8') ?>" class="px-5 py-2.5 rounded-xl border transition <?= htmlspecialchars($tabClass($tab === 'requests'), ENT_QUOTES, 'UTF-8') ?>">
            <span class="inline-flex items-center gap-2">
                <span><?= $tr('ui.requests') ?></span>
                <span
                    id="friends-requests-tab-badge"
                    class="min-w-[1.25rem] h-5 px-1 rounded-full bg-emerald-600 text-white text-xs inline-flex items-center justify-center <?= $incomingRequestCount > 0 ? '' : 'hidden' ?>"
                ><?= (int)$incomingRequestCount ?></span>
            </span>
        </a>
    </div>

    <?php if ($tab === 'requests'): ?>
        <section>
            <?php
                $incomingRequests = $pendingIncoming ?? [];
                $outgoingRequests = $pendingOutgoing ?? [];
                $hasRequests = !empty($incomingRequests) || !empty($outgoingRequests);
            ?>
            <?php if (!$hasRequests): ?>
                <p class="text-zinc-400 text-sm"><?= $tr('ui.no_pending_requests') ?></p>
            <?php else: ?>
                        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-3">
                    <?php foreach ($incomingRequests as $request): ?>
                        <?php $requestAvatar = User::avatarUrl($request); ?>
                        <div class="bg-zinc-800 rounded-xl p-3">
                            <div class="flex items-center justify-between gap-3">
                                <div class="flex items-center gap-3 min-w-0">
                                    <?php if ($requestAvatar): ?>
                                        <img src="<?= htmlspecialchars($requestAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="<?= $tr('ui.user_avatar', ['name' => $request->username]) ?>" class="w-9 h-9 rounded-full object-cover border border-zinc-700">
                                    <?php else: ?>
                                        <div class="w-9 h-9 rounded-full border border-zinc-700 flex items-center justify-center font-semibold text-sm <?= htmlspecialchars(User::avatarColorClasses($request->user_number), ENT_QUOTES, 'UTF-8') ?>">
                                            <?= htmlspecialchars(User::avatarInitial($request->username), ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                    <?php endif; ?>
                                    <div class="min-w-0">
                                        <div class="font-medium truncate"><?= htmlspecialchars($request->username, ENT_QUOTES, 'UTF-8') ?></div>
                                        <div class="text-[11px] text-emerald-400 mt-0.5"><?= $tr('ui.incoming_request') ?></div>
                                    </div>
                                </div>
                                <button class="bg-emerald-600 hover:bg-emerald-500 text-sm px-3 py-1.5 rounded-lg" data-app-action="accept-friend-request" data-user-id="<?= (int)$request->requester_id ?>"><?= $tr('ui.accept') ?></button>
                            </div>
                        </div>
                    <?php endforeach; ?>

                    <?php foreach ($outgoingRequests as $request): ?>
                        <?php $requestAvatar = User::avatarUrl($request); ?>
                        <div class="bg-zinc-800 rounded-xl p-3">
                            <div class="flex items-center justify-between gap-3">
                                <div class="flex items-center gap-3 min-w-0">
                                    <?php if ($requestAvatar): ?>
                                        <img src="<?= htmlspecialchars($requestAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="<?= $tr('ui.user_avatar', ['name' => $request->username]) ?>" class="w-9 h-9 rounded-full object-cover border border-zinc-700">
                                    <?php else: ?>
                                        <div class="w-9 h-9 rounded-full border border-zinc-700 flex items-center justify-center font-semibold text-sm <?= htmlspecialchars(User::avatarColorClasses($request->user_number), ENT_QUOTES, 'UTF-8') ?>">
                                            <?= htmlspecialchars(User::avatarInitial($request->username), ENT_QUOTES, 'UTF-8') ?>
                                        </div>
                                    <?php endif; ?>
                                    <div class="min-w-0">
                                        <div class="font-medium truncate"><?= htmlspecialchars($request->username, ENT_QUOTES, 'UTF-8') ?></div>
                                        <div class="text-[11px] text-zinc-400 mt-0.5"><?= $tr('ui.outgoing_request') ?></div>
                                    </div>
                                </div>
                                <button class="bg-zinc-700 hover:bg-zinc-600 text-sm px-3 py-1.5 rounded-lg" data-app-action="cancel-friend-request" data-user-id="<?= (int)($request->target_user_id ?? 0) ?>"><?= $tr('ui.cancel') ?></button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <section>
                    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-3 gap-3">
                <?php if (empty($friendList)): ?>
                    <p class="text-zinc-400 text-sm"><?= $tr('ui.no_friends_in_this_list') ?></p>
                <?php else: ?>
                    <?php foreach ($friendList as $friend): ?>
                        <?php $friendAvatar = User::avatarUrl($friend); ?>
                        <a href="<?= htmlspecialchars(base_url('/u/' . User::formatUserNumber($friend->user_number)), ENT_QUOTES, 'UTF-8') ?>" class="block bg-zinc-800 rounded-xl p-3 hover:bg-zinc-700 transition">
                            <div class="flex items-center gap-3 min-w-0">
                                <?php if ($friendAvatar): ?>
                                    <img src="<?= htmlspecialchars($friendAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="<?= $tr('ui.user_avatar', ['name' => $friend->username]) ?>" class="w-9 h-9 rounded-full object-cover border border-zinc-700">
                                <?php else: ?>
                                    <div class="w-9 h-9 rounded-full border border-zinc-700 flex items-center justify-center font-semibold text-sm <?= htmlspecialchars(User::avatarColorClasses($friend->user_number), ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars(User::avatarInitial($friend->username), ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                <?php endif; ?>
                                <div class="min-w-0">
                                    <div class="font-medium truncate flex items-center gap-2">
                                        <span class="truncate"><?= htmlspecialchars($friend->username, ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php if ((int)($friend->is_favorite ?? 0) === 1): ?>
                                            <i class="fa-solid fa-star text-amber-400 text-[10px]" title="<?= $tr('ui.favorite') ?>"></i>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-xs <?= htmlspecialchars($friend->effective_status_text_class ?? 'text-zinc-500', ENT_QUOTES, 'UTF-8') ?> mt-0.5">
                                        <?= $tr('ui.' . (User::normalizePresenceStatus($friend->effective_status ?? null) ?? 'offline')) ?>
                                    </div>
                                </div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>
    <?php endif; ?>
    </section>

    <div class="grid grid-cols-1 2xl:grid-cols-2 gap-3 items-start">
    <div class="min-w-8">

    <section class="mb-6">
        <h2 class="text-xl font-semibold text-zinc-300 mb-3"><?= $tr('ui.groups') ?></h2>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <?php if (!empty($lastGroupChat)): ?>
                <a href="<?= htmlspecialchars(base_url('/c/' . User::formatUserNumber((string)$lastGroupChat->chat_number)), ENT_QUOTES, 'UTF-8') ?>" class="block bg-zinc-800 rounded-xl p-3 hover:bg-zinc-700 transition">
                    <div class="flex items-center gap-3 min-w-0">
                        <div class="w-9 h-9 rounded-full border border-zinc-700 flex items-center justify-center bg-zinc-900 text-zinc-300">
                            <i class="fa fa-user-group text-sm"></i>
                        </div>
                        <div class="min-w-0">
                            <div class="font-medium truncate"><?= htmlspecialchars((string)$lastGroupChat->chat_title, ENT_QUOTES, 'UTF-8') ?></div>
                            <p class="text-xs text-zinc-400 mt-1"><?= $tr('ui.your_most_recently_active_group') ?></p>
                        </div>
                    </div>
                </a>
            <?php endif; ?>

            <button type="button" data-app-action="create-group-chat" class="w-full bg-zinc-800 hover:bg-zinc-700 rounded-xl p-3 flex items-center gap-3 transition">
                <div class="w-9 h-9 rounded-full border border-zinc-700 flex items-center justify-center bg-zinc-900 text-zinc-300">
                    <i class="fa fa-user-group text-sm"></i>
                </div>
                <div class="min-w-0 text-left">
                    <span class="font-medium block"><?= $tr('ui.new_group') ?></span>
                    <p class="text-xs text-zinc-400 mt-1"><?= $tr('ui.make_something_awesome') ?></p>
                </div>
            </button>
        </div>
    </section>

    <?php if (($invitesEnabled ?? false) === true): ?>
        <?php $inviteProfileUrl = base_url('/u/' . User::formatUserNumber((string)Auth::user()->user_number)); ?>
        <section class="mt-8">
            <h2 class="text-xl font-semibold text-zinc-300 mb-2"><?= $tr('ui.invites') ?></h2>
            <p class="text-zinc-400 text-sm mb-4 leading-relaxed">
                <?= $tr('ui.invite_your_friends_family_or_teammates') ?>
            </p>

            <a href="<?= htmlspecialchars(base_url('/settings'), ENT_QUOTES, 'UTF-8') ?>"
            class="inline-flex items-center gap-2 text-sm text-emerald-400 hover:text-emerald-300 transition">
                <?= $tr('ui.manage_invites') ?> <i class="fa fa-arrow-right text-xs"></i>
            </a>
        </section>
    <?php endif; ?>

    </div><!-- end left column -->
    <div class="min-w-0"><!-- right column -->

    <section class="mt-0">
        <div class="flex items-center justify-between gap-3 mb-4">
            <h2 class="text-xl font-semibold text-zinc-300"><?= $tr('ui.posts') ?></h2>
            <div class="flex items-center gap-3">
                <button type="button" data-app-action="new-post" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-sm transition">
                    <i class="fa fa-plus text-xs"></i> <?= $tr('ui.new_post') ?>
                </button>
            </div>
        </div>

        <?php
            $recentPosts = $recentFriendPosts ?? [];
            $dashboardCurrentUser = Auth::user();
            $dashboardCurrentUserId = (int)($dashboardCurrentUser->id ?? 0);
        ?>
        <?php if (empty($recentPosts)): ?>
            <p class="text-zinc-400 text-sm"><?= $tr('ui.no_posts_from_friends_yet') ?></p>
        <?php else: ?>
            <div class="space-y-3">
                <?php foreach ($recentPosts as $post): ?>
                    <?php
                        $postId = (int)($post->id ?? 0);
                        $postContent = trim((string)($post->content ?? ''));
                        if ($postId <= 0 || $postContent === '') {
                            continue;
                        }
                        $postOwnerId = (int)($post->user_id ?? 0);
                        $isOwnPost = $postOwnerId > 0 && $dashboardCurrentUserId > 0 && $postOwnerId === $dashboardCurrentUserId;
                        $postContainerClass = $isOwnPost ? 'bg-zinc-900' : 'bg-zinc-800';
                        $postAuthorUsername = htmlspecialchars((string)($post->username ?? ''), ENT_QUOTES, 'UTF-8');
                        $postAuthorNumber = (string)($post->user_number ?? '');
                        $postAuthorUrl = base_url('/u/' . User::formatUserNumber($postAuthorNumber));
                        $postCreatedAtRaw = trim((string)($post->created_at ?? ''));
                        $postCreatedAtLabel = \Causette\Localization\DisplayPreferences::formatTimestamp($postCreatedAtRaw)
                            ?: \Causette\Localization\Locale::current()->text('ui.unknown_date');
                        $postDestinationUrl = base_url('/posts?post=' . $postId);
                        $postAvatar = User::avatarUrl($post);
                    ?>
                    <article
                        class="<?= htmlspecialchars($postContainerClass, ENT_QUOTES, 'UTF-8') ?> rounded-xl p-3 cursor-pointer hover:bg-zinc-700 transition"
                        data-dashboard-post-url="<?= htmlspecialchars($postDestinationUrl, ENT_QUOTES, 'UTF-8') ?>"
                        role="link"
                        tabindex="0"
                        title="<?= $tr('ui.open_this_post') ?>"
                    >
                        <div class="flex items-center gap-2 mb-2">
                            <?php if ($postAvatar): ?>
                                <img src="<?= htmlspecialchars($postAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="<?= $tr('ui.user_avatar', ['name' => $post->username]) ?>" class="w-7 h-7 rounded-full object-cover border border-zinc-700">
                            <?php else: ?>
                                <div class="w-7 h-7 rounded-full border border-zinc-700 flex items-center justify-center font-semibold text-xs <?= htmlspecialchars(User::avatarColorClasses($postAuthorNumber), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars(User::avatarInitial((string)($post->username ?? '')), ENT_QUOTES, 'UTF-8') ?>
                                </div>
                            <?php endif; ?>
                            <a href="<?= htmlspecialchars($postAuthorUrl, ENT_QUOTES, 'UTF-8') ?>" class="text-sm font-medium text-zinc-200 hover:text-white transition"><?= $postAuthorUsername ?></a>
                            <span class="text-xs text-zinc-500 ml-auto" data-utc="<?= htmlspecialchars($postCreatedAtRaw, ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($postCreatedAtRaw, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($postCreatedAtLabel, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <p class="text-sm text-zinc-100 whitespace-pre-wrap break-words leading-6"><?= nl2br(htmlspecialchars($postContent, ENT_QUOTES, 'UTF-8')) ?></p>
                    </article>
                <?php endforeach; ?>
            </div>
            <div class="mt-4">
                <a href="<?= htmlspecialchars(base_url('/posts'), ENT_QUOTES, 'UTF-8') ?>" class="inline-flex items-center gap-2 text-sm text-emerald-400 hover:text-emerald-300 transition">
                    <?= $tr('ui.all_posts') ?> <i class="fa fa-arrow-right text-xs"></i>
                </a>
            </div>
        <?php endif; ?>
    </section>

    </div><!-- end right column -->
    </div><!-- end two-column grid -->
</div>
