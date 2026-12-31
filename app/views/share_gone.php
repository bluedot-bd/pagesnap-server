<?php
/**
 * Shown when a share link is expired, revoked or out of downloads.
 *
 * @var string $state
 * @var array $share
 * @var ?array $file
 */
$copy = [
    'expired' => ['This link has expired', 'Share links stop working automatically after their expiry time. Ask the sender for a new link.', 'clock'],
    'revoked' => ['This link was revoked', 'The sender turned this link off, so it can no longer be used. Ask them for a new one if you still need the file.', 'ban'],
    'exhausted' => ['This link reached its download limit', 'The sender set a maximum number of downloads for this link and it has been reached. Ask them for a new link.', 'download'],
];
[$heading, $message, $iconName] = $copy[$state] ?? ['This link is no longer available', 'Ask the sender for a new link.', 'link'];
?>
<section class="card guest-card guest-card-center" aria-labelledby="gone-title">
  <div class="empty-icon"><?= icon($iconName) ?></div>
  <h1 class="guest-title" id="gone-title"><?= e($heading) ?></h1>
  <p class="guest-desc"><?= e($message) ?></p>
  <?php if (!empty($file['name'])): ?>
    <p class="guest-desc">File: <strong><?= e((string) $file['name']) ?></strong></p>
  <?php endif; ?>
</section>
