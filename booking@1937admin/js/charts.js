/**
 * Admin charts (Phase 11). Draws every <canvas data-chart='{"type","label","labels","data","format","symbol"}'>
 * with Chart.js (libs/chart.js/chart.min.js must be loaded first). Markup comes from chart_canvas() in
 * functions/reports.php; each chart has a data table next to it, so the canvas is never the only way to read it.
 * One series per chart in the brand colour → no legend; hover tooltips show the exact value.
 */
(function () {
    'use strict';

    function cssVar(name, fallback) {
        var v = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
        return v || fallback;
    }

    function formatValue(value, cfg) {
        if (cfg.format === 'money') {
            var whole = Math.round(value) === value;
            return cfg.symbol + Number(value).toLocaleString('en-IN', {
                minimumFractionDigits: whole ? 0 : 2,
                maximumFractionDigits: 2
            });
        }
        return Number(value).toLocaleString('en-IN');
    }

    function draw(canvas) {
        var cfg;
        try {
            cfg = JSON.parse(canvas.getAttribute('data-chart'));
        } catch (e) {
            return;
        }
        var horizontal = cfg.type === 'hbar';
        var ink = cssVar('--muted', '#6B6475');
        var grid = cssVar('--border', '#ECE7EA');
        var colour = cssVar('--primary', '#8B1E4F');
        var valueAxis = {
            beginAtZero: true,
            grid: { color: grid, drawBorder: false },
            ticks: {
                color: ink,
                precision: cfg.format === 'count' ? 0 : undefined,
                maxTicksLimit: 6,
                callback: function (v) { return formatValue(v, cfg); }
            }
        };
        var labelAxis = {
            grid: { display: false, drawBorder: false },
            ticks: { color: ink, autoSkip: true, maxRotation: 0, autoSkipPadding: 12 }
        };

        new Chart(canvas, {
            type: 'bar',
            data: {
                labels: cfg.labels,
                datasets: [{
                    label: cfg.label,
                    data: cfg.data,
                    backgroundColor: colour,
                    hoverBackgroundColor: cssVar('--primary-dark', '#6E173E'),
                    borderRadius: 4,
                    borderSkipped: 'start',
                    maxBarThickness: 28
                }]
            },
            options: {
                indexAxis: horizontal ? 'y' : 'x',
                responsive: true,
                maintainAspectRatio: false,
                animation: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 250 },
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        displayColors: false,
                        callbacks: {
                            label: function (ctx) {
                                return cfg.label + ': ' + formatValue(horizontal ? ctx.parsed.x : ctx.parsed.y, cfg);
                            }
                        }
                    }
                },
                scales: horizontal ? { x: valueAxis, y: labelAxis } : { x: labelAxis, y: valueAxis }
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (typeof Chart === 'undefined') {
            return;   // library missing: the data tables still show every figure
        }
        Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
        Chart.defaults.font.size = 12;
        document.querySelectorAll('canvas[data-chart]').forEach(draw);
    });
})();
