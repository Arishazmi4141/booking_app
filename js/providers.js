/**
 * Provider listing filters (providers.php). Without JavaScript the filter form is a normal GET form;
 * with it, results are refreshed in place via ajax/get-providers.php and the URL is kept in sync (shareable).
 * The results HTML comes from the server already escaped (same PHP template as the first page).
 */
(function () {
    'use strict';

    var form = document.querySelector('[data-provider-filters]');
    var results = document.getElementById('provider-results');
    var summary = document.getElementById('provider-summary');
    if (!form || !results || !summary) return;

    var endpoint = form.getAttribute('data-endpoint');
    var pagePath = form.getAttribute('action');
    var requestNo = 0;
    var typingTimer = null;

    function formQuery() {
        var params = new URLSearchParams();
        new FormData(form).forEach(function (value, key) {
            value = String(value).trim();
            if (value !== '' && !(key === 'sort' && value === 'recommended')) params.append(key, value);
        });
        return params;
    }

    function load(params, scroll) {
        var mine = ++requestNo;
        results.setAttribute('aria-busy', 'true');
        results.classList.add('is-loading');
        App.request(endpoint + '?' + params.toString()).then(function (res) {
            if (mine !== requestNo) return;                    // a newer request is on its way
            if (!res.success) {
                App.toast(res.message || 'Could not load companions. Please try again.', 'error');
                return;
            }
            results.innerHTML = res.data.html;                 // server-rendered, escaped HTML
            summary.textContent = res.data.summary;
            var qs = new URLSearchParams(res.data.query || {}).toString();
            history.replaceState(null, '', pagePath + (qs ? '?' + qs : ''));
            if (scroll) summary.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }).finally(function () {
            if (mine !== requestNo) return;
            results.removeAttribute('aria-busy');
            results.classList.remove('is-loading');
        });
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        clearTimeout(typingTimer);
        load(formQuery(), false);
    });

    // Selects, date and price apply as soon as they change; the text search waits until typing pauses.
    form.addEventListener('change', function (e) {
        if (e.target.name === 'q') return;
        load(formQuery(), false);
    });
    form.addEventListener('input', function (e) {
        if (e.target.name !== 'q') return;
        clearTimeout(typingTimer);
        typingTimer = setTimeout(function () { load(formQuery(), false); }, 450);
    });

    function resetFilters(e) {
        e.preventDefault();
        Array.prototype.forEach.call(form.elements, function (el) {
            if (el.type === 'hidden' || !el.name) return;
            if (el.tagName === 'SELECT') el.selectedIndex = 0;
            else el.value = '';
        });
        load(formQuery(), false);
    }

    form.addEventListener('click', function (e) {
        if (e.target.closest('[data-filter-reset]')) resetFilters(e);
    });

    results.addEventListener('click', function (e) {
        if (e.target.closest('[data-filter-reset]')) {
            resetFilters(e);
            return;
        }
        var link = e.target.closest('.pagination a');
        if (!link) return;
        e.preventDefault();
        load(new URL(link.href, window.location.href).searchParams, true);
    });
})();
