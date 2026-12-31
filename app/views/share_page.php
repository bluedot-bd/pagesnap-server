<?php
/**
 * Public page for an active share link (no admin session needed).
 *
 * @var array $share
 * @var array $file
 * @var string $kind
 * @var string $preview
 * @var string $textPreview
 */
$token = (string) $share['token'];
$viewUrl = url('/s/' . $token . '/view');
$downloadUrl = url('/s/' . $token . '/download');
$remaining = null;
if ($share['max_downloads'] !== null) {
    $remaining = max(0, (int) $share['max_downloads'] - (int) $share['download_count']);
}
?>
<section class="card share-card" aria-label="Shared file">
  <div class="share-head">
    <span class="file-icon" data-kind="<?= e($kind) ?>"><?= icon(kind_icon($kind)) ?></span>
    <div class="share-title-wrap">
      <h1 class="share-title"><?= e($file['name']) ?></h1>
      <div class="share-meta">
        <span class="badge badge-outline"><?= icon('lock') ?>Private link</span>
        <span><?= e(kind_label($kind)) ?></span>
        <span class="sep">·</span>
        <span><?= e(format_bytes((int) $file['size'])) ?></span>
        <span class="sep">·</span>
        <span>Link expires <?= time_tag((string) $share['expires_at'], 'relative') ?></span>
      </div>
    </div>
  </div>

  <div class="share-preview">
    <?php if ($preview === 'image'): ?>
      <div class="preview preview-image"><img src="<?= e($viewUrl) ?>" alt="<?= e($file['name']) ?>"></div>
    <?php elseif ($preview === 'pdf'): ?>
      <div class="preview"><iframe class="preview-frame" src="<?= e($viewUrl) ?>" title="<?= e($file['name']) ?>"></iframe></div>
    <?php elseif ($preview === 'text'): ?>
      <div class="preview"><pre class="preview-text"><?= e($textPreview !== '' ? $textPreview : 'This file is empty.') ?></pre></div>
    <?php elseif ($preview === 'audio'): ?>
      <div class="preview preview-media"><audio controls preload="metadata" src="<?= e($viewUrl) ?>"></audio></div>
    <?php elseif ($preview === 'video'): ?>
      <div class="preview preview-media"><video controls preload="metadata" src="<?= e($viewUrl) ?>"></video></div>
    <?php else: ?>
      <div class="preview preview-none">
        <span class="file-icon" data-kind="<?= e($kind) ?>"><?= icon(kind_icon($kind)) ?></span>
        <span class="preview-none-title"><?= e($file['name']) ?></span>
        <span class="preview-none-desc">This file type can’t be previewed in the browser. Download it to open it.</span>
      </div>
    <?php endif; ?>
  </div>

  <div class="share-foot">
    <a class="btn btn-primary btn-lg" href="<?= e($downloadUrl) ?>"><?= icon('download') ?>Download</a>
    <span class="share-note">
      <?= icon('clock') ?>
      <span>Available <?= time_tag((string) $share['expires_at'], 'relative') ?><?= $remaining !== null ? ' · ' . $remaining . ' ' . ($remaining === 1 ? 'download' : 'downloads') . ' left' : '' ?></span>
    </span>
  </div>
</section>
<p class="share-footnote">Shared privately through Page Snap Server. This link was created just for you — please don’t forward it.</p>
