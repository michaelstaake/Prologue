<?php require_once __DIR__ . '/../../core/AttachmentBudget.php'; ?>
<dialog id="message-thread" class="message-thread" aria-labelledby="message-thread-title">
    <div class="message-thread-heading">
        <h2 id="message-thread-title"><?= $tr('ui.thread_title') ?></h2>
        <div class="message-thread-header-actions">
            <button type="button" class="message-thread-follow" data-thread-follow aria-pressed="false" hidden><?= $tr('ui.thread_follow') ?></button>
            <button type="button" class="conversation-switcher-close" data-thread-close aria-label="<?= $tr('ui.close') ?>" autofocus>
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>
    </div>
    <div class="message-thread-history" role="region" aria-label="<?= $tr('ui.thread_history') ?>" tabindex="0">
        <div data-thread-root></div>
        <button type="button" data-thread-older hidden><?= $tr('ui.thread_older') ?></button>
        <ol data-thread-replies></ol>
    </div>
    <div class="message-thread-status" data-thread-status role="status"></div>
    <form class="message-thread-form" data-thread-form hidden>
        <label for="message-thread-input"><?= $tr('ui.thread_reply') ?></label>
        <textarea id="message-thread-input" name="content" rows="2" maxlength="4096"></textarea>
        <ul class="message-thread-pending" data-thread-pending-attachments hidden></ul>
        <div class="message-thread-files">
            <label for="message-thread-attachments"><?= $tr('ui.attachments') ?></label>
            <input id="message-thread-attachments" type="file" data-thread-attachment-picker multiple
                data-max-count="<?= \Causette\Storage\AttachmentBudget::pendingLimit() ?>"
                accept="<?= htmlspecialchars(implode(',', array_map(static fn(string $extension): string => '.' . $extension, Attachment::acceptedExtensions())), ENT_QUOTES, 'UTF-8') ?>">
        </div>
        <button type="submit"><?= $tr('ui.send') ?></button>
    </form>
</dialog>
