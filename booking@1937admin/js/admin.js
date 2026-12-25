/**
 * Admin panel JavaScript (loaded after js/main.js, so window.App is available).
 *
 *   data-sidebar-toggle      collapses the sidebar (desktop) / opens the drawer (mobile)
 *   data-datatable           on a <table>: search, sort, pagination (needs libs/simple-datatables on the page)
 */
(function () {
    'use strict';

    var body = document.body;
    var mobile = function () { return window.innerWidth <= 991; };

    // ------------------------------------------------------------- sidebar
    document.addEventListener('click', function (e) {
        if (e.target.closest('[data-sidebar-toggle]')) {
            if (mobile()) {
                body.classList.toggle('sidebar-open');
            } else {
                var collapsed = body.classList.toggle('sidebar-collapsed');
                localStorage.setItem('adminSidebarCollapsed', collapsed ? '1' : '0');
            }
            return;
        }
        if (e.target.closest('[data-sidebar-close]')) {
            body.classList.remove('sidebar-open');
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') body.classList.remove('sidebar-open');
    });

    window.addEventListener('resize', function () {
        if (!mobile()) body.classList.remove('sidebar-open');
    });

    // ---------------------------------------------------------- datatables
    // Runs after all scripts (page libraries are loaded after this file).
    document.addEventListener('DOMContentLoaded', function () {
        if (!window.simpleDatatables) return;
        document.querySelectorAll('table[data-datatable]').forEach(function (table) {
            new simpleDatatables.DataTable(table, {
                perPage: parseInt(table.getAttribute('data-per-page') || '25', 10),
                perPageSelect: [10, 25, 50, 100],
                searchable: table.getAttribute('data-searchable') !== 'false',
                labels: {
                    placeholder: 'Search…',
                    noRows: 'No records found',
                    info: 'Showing {start}–{end} of {rows}'
                }
            });
        });
    });
})();
