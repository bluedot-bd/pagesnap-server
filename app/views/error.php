<?php
/**
 * @var string $heading
 * @var string $message
 * @var string $icon
 */
?>
<section class="card guest-card guest-card-center" aria-labelledby="error-title">
  <div class="empty-icon"><?= icon($icon ?? 'alert-triangle') ?></div>
  <h1 class="guest-title" id="error-title"><?= e($heading ?? 'Something went wrong') ?></h1>
  <p class="guest-desc"><?= e($message ?? '') ?></p>
  <a class="btn btn-outline" href="<?= e(url('/files')) ?>"><?= icon('arrow-left') ?>Back to files</a>
</section>
