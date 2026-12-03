<?php
$tr = \Causette\Localization\Locale::current()->html(...);
$escape = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<section class="search-page flex-1 p-4 lg:p-8 overflow-auto">
    <h1 class="text-3xl font-bold mb-6"><?= $tr('ui.followed_threads') ?></h1>
    <?php if ($threads === []): ?>
        <p class="text-zinc-400"><?= $tr('ui.followed_threads_empty') ?></p>
    <?php else: ?>
        <ul class="max-w-3xl space-y-2">
            <?php foreach ($threads as $thread): ?>
                <li>
                    <a class="block border border-zinc-700 rounded p-3 break-words hover:bg-zinc-800"
                       href="<?= $escape(base_url($thread['path'])) ?>">
                        <div class="flex flex-wrap justify-between gap-2 text-sm text-zinc-400">
                            <bdi><?= $escape($thread['chat']) ?></bdi>
                            <span><?= $escape(\Causette\Localization\DisplayPreferences::formatTimestamp($thread['createdAt'])) ?></span>
                        </div>
                        <bdi class="font-semibold"><?= $escape($thread['author']) ?></bdi>
                        <p class="mt-1 whitespace-pre-wrap"><?= $thread['preview'] === ''
                            ? $tr('ui.followed_thread_attachment') : $escape($thread['preview']) ?></p>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($hasNewerPage || $olderCursor !== null): ?>
        <div class="flex flex-wrap gap-3 mt-4">
            <?php if ($hasNewerPage): ?>
                <a class="px-3 py-2 rounded border border-zinc-700 hover:bg-zinc-800"
                   href="<?= $escape(base_url('/followed-threads')) ?>"><?= $tr('ui.followed_threads_newest') ?></a>
            <?php endif; ?>
            <?php if ($olderCursor !== null): ?>
                <a class="px-3 py-2 rounded border border-zinc-700 hover:bg-zinc-800"
                   href="<?= $escape(base_url('/followed-threads?before=' . $olderCursor)) ?>"><?= $tr('ui.followed_threads_older') ?></a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
