<?php if (isset($captchaProvider, $captchaSiteKey)): ?>
    <?php $captchaLocale = \Causette\Localization\Locale::current(); ?>
    <div class="mb-4"><?= $captchaProvider->getWidgetHtml($captchaSiteKey, $captchaLocale) ?></div>
    <script nonce="<?= \Causette\Security\ContentSecurityPolicy::nonce() ?>" src="<?= htmlspecialchars($captchaProvider->getScriptUrl($captchaLocale), ENT_QUOTES, 'UTF-8') ?>" async defer></script>
<?php endif; ?>
