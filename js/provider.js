/** Provider profile (provider.php): clicking a gallery thumbnail shows it as the main photo. */
(function () {
    'use strict';

    var main = document.getElementById('profile-main-photo');
    if (!main) return;

    document.addEventListener('click', function (e) {
        var thumb = e.target.closest('[data-gallery-src]');
        if (!thumb) return;
        main.src = thumb.getAttribute('data-gallery-src');
        document.querySelectorAll('[data-gallery-src]').forEach(function (btn) {
            var active = btn === thumb;
            btn.classList.toggle('is-active', active);
            btn.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    });
})();
