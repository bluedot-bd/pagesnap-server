<?php
/**
 * Guest layout for login, setup, error pages and the public share page.
 *
 * @var string $content
 * @var string $title
 */
$flashes = flash_pull();
$serverName = (string) setting('server_name', 'Page Snap Server');
$isWide = !empty($wide);
?>
<!doctype html>
<html lang="en" data-base="<?= e(base_path()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title><?= e($title) ?></title>
<script src="<?= e(asset('theme.js')) ?>"></script>
<link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
<link rel="icon" type="image/png" sizes="192x192" href="<?= e(asset('logo-192.png')) ?>">
<link rel="apple-touch-icon" href="<?= e(asset('apple-touch-icon.png')) ?>">
</head>
<body class="guest">
  <header class="guest-bar">
    <a class="guest-brand" href="<?= e(url('/')) ?>">
      <?= brand_mark() ?>
      <span class="brand-name"><?= e($serverName) ?></span>
    </a>
    <div class="theme-switch" role="group" aria-label="Theme">
      <button type="button" data-theme-set="light" aria-label="Light theme" title="Light"><?= icon('sun') ?></button>
      <button type="button" data-theme-set="dark" aria-label="Dark theme" title="Dark"><?= icon('moon') ?></button>
      <button type="button" data-theme-set="system" aria-label="System theme" title="System"><?= icon('monitor') ?></button>
    </div>
  </header>
  <main class="guest-main<?= $isWide ? ' is-wide' : '' ?>" id="main">
    <?php if ($flashes): ?>
      <div class="flash-stack" role="status" aria-live="polite">
        <?php foreach ($flashes as $f):
            $type = in_array($f['type'], ['success', 'error', 'info'], true) ? $f['type'] : 'info';
            $iconName = $type === 'success' ? 'circle-check' : ($type === 'error' ? 'circle-alert' : 'info');
        ?>
          <div class="alert alert-<?= e($type) ?>">
            <?= icon($iconName) ?>
            <div class="alert-body"><?= e($f['message']) ?></div>
            <button type="button" class="alert-close" data-dismiss aria-label="Dismiss"><?= icon('x') ?></button>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
    <?= $content ?>
    <?= credit_line('guest-credit') ?>
  </main>
  <div class="toast-root" id="toast-root" aria-live="polite"></div>
  <script src="<?= e(asset('guest.js')) ?>"></script>
</body>
</html>
