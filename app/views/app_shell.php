<?php
/**
 * HTML shell for the React admin app (assets/ui, source in frontend/).
 *
 * Served for every non-API GET route. React Router takes over from here and
 * navigates with the History API, so moving between Files, Shares, Phones,
 * Codes and Settings never reloads the page. The only data handed over inline
 * is the base path and version (as a non-executable JSON block, allowed by
 * the self-only CSP).
 *
 * @var array{js:string[], css:string[]} $uiAssets set below by web_app_shell()
 */
$ui = ui_assets();
$boot = ['base' => base_path(), 'version' => APP_VERSION];
$jsonFlags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<!doctype html>
<html lang="en" data-base="<?= e(base_path()) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light dark">
<title>Page Snap Server</title>
<meta name="description" content="Self-hosted private file server for Page Snap scans. Made with love by Bluedot Technology Ltd.">
<script src="<?= e(asset('theme.js')) ?>"></script>
<link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
<?php foreach ($ui['css'] as $href): ?>
<link rel="stylesheet" href="<?= e($href) ?>">
<?php endforeach; ?>
<link rel="icon" type="image/png" sizes="192x192" href="<?= e(asset('logo-192.png')) ?>">
<link rel="apple-touch-icon" href="<?= e(asset('apple-touch-icon.png')) ?>">
</head>
<body>
<div id="root"></div>
<script type="application/json" id="pagesnap-boot"><?= json_encode($boot, $jsonFlags) ?></script>
<?php foreach ($ui['js'] as $src): ?>
<script type="module" src="<?= e($src) ?>"></script>
<?php endforeach; ?>
</body>
</html>
