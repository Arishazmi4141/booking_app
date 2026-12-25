<?php
/** Admin layout — bottom part. Closes <main>, loads shared + page scripts ($extraJs). */
?>
        </main>
        <footer class="admin-footer">
            <span>&copy; <?= date('Y') ?> <?= e(setting('site_name', 'Booking App')) ?></span>
            <span>Server time: <?= e(date('d M Y, h:i A')) ?> (<?= e(APP_TIMEZONE) ?>)</span>
        </footer>
    </div>
</div>

<div class="toast-region" role="status" aria-live="polite"></div>
<script src="<?= e(asset('libs/sweetalert2/sweetalert2.min.js')) ?>"></script>
<script src="<?= e(asset('js/main.js')) ?>"></script>
<script src="<?= e(asset(ADMIN_DIR . '/js/admin.js')) ?>"></script>
<?php foreach (($extraJs ?? []) as $js): ?>
<script src="<?= e(asset($js)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
