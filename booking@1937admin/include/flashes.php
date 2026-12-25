<?php
/** Renders queued flash messages (used by header.php and auth-header.php). */
foreach (get_flashes() as $flash):
    $type = in_array($flash['type'], ['success', 'error', 'warning', 'info'], true) ? $flash['type'] : 'info';
    $icon = ['success' => 'fa-circle-check', 'error' => 'fa-circle-exclamation', 'warning' => 'fa-triangle-exclamation', 'info' => 'fa-circle-info'][$type];
?>
    <div class="alert alert-<?= e($type) ?>" role="<?= $type === 'error' ? 'alert' : 'status' ?>">
        <i class="fa-solid <?= e($icon) ?>" aria-hidden="true"></i>
        <div class="alert-body"><?= e($flash['message']) ?></div>
        <button class="alert-close" type="button" data-dismiss="alert" aria-label="Dismiss">&times;</button>
    </div>
<?php endforeach;
