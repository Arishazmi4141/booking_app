/**
 * Booking wizard (booking.php): Service → Date → Time → Location → Review, one step visible at a time.
 * Free dates and times come from ajax/get-available-dates.php and ajax/get-slots.php; the booking is created by
 * ajax/create-booking.php, which re-checks EVERYTHING on the server — this file only guides the customer.
 * All text from the server is inserted with textContent (never as HTML).
 */
(function () {
    'use strict';

    var form = document.querySelector('[data-booking-form]');
    if (!form || !window.PAGE) return;

    var P = window.PAGE;
    var STEPS = ['service', 'date', 'time', 'location', 'review'];
    var current = 'service';
    var state = { service: '', date: '', dateLabel: '', time: '', timeLabel: '' };
    var dateInput = form.querySelector('[data-field-date]');
    var timeInput = form.querySelector('[data-field-time]');
    var branchMap = null;
    var branchMarker = null;

    function $(sel, root) { return (root || form).querySelector(sel); }
    function $all(sel, root) { return Array.prototype.slice.call((root || form).querySelectorAll(sel)); }
    function checked(name) { var el = form.querySelector('input[name="' + name + '"]:checked'); return el ? el.value : ''; }
    function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }

    // ------------------------------------------------------------------ steps
    function showStep(name, noFocus) {
        current = name;
        var index = STEPS.indexOf(name);
        $all('[data-step]').forEach(function (s) { s.hidden = s.getAttribute('data-step') !== name; });
        $all('[data-step-label]', document).forEach(function (li) {
            var i = STEPS.indexOf(li.getAttribute('data-step-label'));
            li.classList.toggle('is-done', i < index);
            li.classList.toggle('is-active', i === index);
            if (i === index) li.setAttribute('aria-current', 'step'); else li.removeAttribute('aria-current');
        });
        if (name === 'location') refreshMaps();
        if (name === 'review') buildReview();
        if (!noFocus) {
            var h = $('[data-step="' + name + '"] h2');
            if (h) h.focus({ preventScroll: true });
            var stepper = document.querySelector('[data-stepper]');
            if (stepper && stepper.getBoundingClientRect().top < 0) stepper.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    function next() {
        if (current === 'service') {
            if (!state.service) return App.toast('Please choose a service.', 'warning');
            loadDates();
        } else if (current === 'date') {
            if (!state.date) return App.toast('Please choose a date.', 'warning');
            loadSlots();
        } else if (current === 'time') {
            if (!state.time) return App.toast('Please choose a time.', 'warning');
            showStep('location');
        } else if (current === 'location') {
            if (validateLocation()) showStep('review');
        }
    }

    function back() {
        var i = STEPS.indexOf(current);
        if (i > 0) showStep(STEPS[i - 1]);
    }

    // ---------------------------------------------------------------- summary
    function setSum(key, value) {
        var target = document.querySelector('[data-sum="' + key + '"]');
        if (target) target.textContent = value || '—';
    }

    function locationText() {
        if (checked('location_type') === 'company') {
            var b = P.branches[checked('company_location_id')];
            return b ? b.text : '';
        }
        var saved = form.querySelector('input[name="address_id"]:checked');
        if (saved && saved.value) return saved.getAttribute('data-address-text');
        var parts = ['address_line', 'landmark', 'city', 'state', 'postal_code'].map(function (n) {
            var input = form.querySelector('[name="' + n + '"]');
            return input ? input.value.trim() : '';
        }).filter(Boolean);
        return parts.join(', ');
    }

    function updateSummary() {
        var s = P.services[state.service];
        setSum('service', s && s.name);
        setSum('duration', s && s.duration);
        setSum('price', s && s.price);
        setSum('date', state.dateLabel);
        setSum('time', state.timeLabel);
        setSum('location', state.time ? locationText() : '');
    }

    // ------------------------------------------------------------------ 1. service
    function chooseService(id) {
        if (id === state.service) return;
        state.service = id;
        state.date = state.dateLabel = state.time = state.timeLabel = '';
        dateInput.value = timeInput.value = '';
        updateSummary();
    }

    $all('input[name="service_id"]').forEach(function (r) {
        r.addEventListener('change', function () { chooseService(r.value); });
    });

    // ------------------------------------------------------------------ 2. dates
    function loadDates(autoDate) {
        var strip = $('[data-dates]');
        var empty = $('[data-dates-empty]');
        strip.textContent = '';
        empty.hidden = true;
        showStep('date');
        strip.setAttribute('aria-busy', 'true');
        App.request(P.urls.dates + '?' + new URLSearchParams({ provider: P.providerId, service: state.service })).then(function (res) {
            strip.removeAttribute('aria-busy');
            if (!res.success) return App.toast(res.message || 'Could not load the dates. Please try again.', 'error');
            var anyFree = false;
            res.data.dates.forEach(function (d) {
                var chip = el('button', 'date-chip');
                chip.type = 'button';
                chip.appendChild(el('span', 'dow', d.dow));
                chip.appendChild(el('span', 'day', d.day));
                chip.appendChild(el('span', 'mon', d.mon));
                chip.setAttribute('data-date', d.date);
                chip.setAttribute('aria-pressed', d.date === state.date ? 'true' : 'false');
                if (d.date === state.date) chip.classList.add('is-selected');
                if (d.free < 1) {
                    chip.disabled = true;
                    chip.setAttribute('aria-label', d.label + ', fully booked');
                } else {
                    anyFree = true;
                    chip.setAttribute('aria-label', d.label + ', ' + d.free + (d.free === 1 ? ' free time' : ' free times'));
                    chip.addEventListener('click', function () { chooseDate(d.date, d.label, chip); });
                }
                strip.appendChild(chip);
            });
            empty.hidden = anyFree;
            if (autoDate) {
                var pre = strip.querySelector('[data-date="' + autoDate + '"]:not([disabled])');
                if (pre) { pre.click(); loadSlots(); return; }
            }
            var sel = strip.querySelector('.is-selected');
            if (sel) sel.scrollIntoView({ block: 'nearest', inline: 'center' });
        });
    }

    function chooseDate(date, label, chip) {
        $all('.date-chip', $('[data-dates]')).forEach(function (c) { c.classList.remove('is-selected'); c.setAttribute('aria-pressed', 'false'); });
        chip.classList.add('is-selected');
        chip.setAttribute('aria-pressed', 'true');
        if (date !== state.date) {
            state.time = state.timeLabel = '';
            timeInput.value = '';
        }
        state.date = date;
        state.dateLabel = label;
        dateInput.value = date;
        updateSummary();
    }

    // ------------------------------------------------------------------ 3. slots
    function loadSlots() {
        var box = $('[data-slots]');
        box.textContent = '';
        $('[data-time-date]').textContent = state.dateLabel;
        showStep('time');
        box.setAttribute('aria-busy', 'true');
        App.request(P.urls.slots + '?' + new URLSearchParams({ provider: P.providerId, service: state.service, date: state.date })).then(function (res) {
            box.removeAttribute('aria-busy');
            if (!res.success) return App.toast(res.message || 'Could not load the times. Please try again.', 'error');
            if (!res.data.free) {
                box.appendChild(el('p', 'text-muted', 'No free times are left on this day. Please go back and choose another date.'));
            }
            var stillFree = false;
            res.data.groups.forEach(function (g) {
                var group = el('div', 'slot-group');
                group.appendChild(el('div', 'slot-group-title', g.title));
                var grid = el('div', 'slot-grid');
                g.slots.forEach(function (s) {
                    var b = el('button', 'slot', s.label);
                    b.type = 'button';
                    if (!s.available) {
                        b.disabled = true;
                        b.setAttribute('aria-label', s.label + ', unavailable');
                    } else {
                        b.setAttribute('aria-label', s.label + ' to ' + s.end_label);
                        b.setAttribute('aria-pressed', s.time === state.time ? 'true' : 'false');
                        if (s.time === state.time) { b.classList.add('is-selected'); stillFree = true; }
                        b.addEventListener('click', function () { chooseTime(s, b); });
                    }
                    grid.appendChild(b);
                });
                group.appendChild(grid);
                box.appendChild(group);
            });
            if (state.time && !stillFree) {            // the time chosen earlier was taken meanwhile
                state.time = state.timeLabel = '';
                timeInput.value = '';
                updateSummary();
            }
        });
    }

    function chooseTime(s, btn) {
        $all('.slot', $('[data-slots]')).forEach(function (b) { b.classList.remove('is-selected'); if (!b.disabled) b.setAttribute('aria-pressed', 'false'); });
        btn.classList.add('is-selected');
        btn.setAttribute('aria-pressed', 'true');
        state.time = s.time;
        state.timeLabel = s.label + ' – ' + s.end_label;
        timeInput.value = s.time;
        updateSummary();
    }

    // ------------------------------------------------------------------ 4. location
    function syncLocationPanels() {
        var type = checked('location_type') || 'customer';
        $all('[data-location-panel]').forEach(function (p) { p.hidden = p.getAttribute('data-location-panel') !== type; });
        var newBox = $('[data-new-address]');
        var savedChoice = form.querySelector('input[name="address_id"]:checked');
        if (newBox) newBox.hidden = !!(savedChoice && savedChoice.value);
        refreshMaps();
        updateSummary();
    }

    function refreshMaps() {
        var picker = $('[data-map-picker]');
        if (picker && !picker.closest('[hidden]')) picker.dispatchEvent(new Event('map-picker:refresh'));
        showBranchOnMap();
    }

    function showBranchOnMap() {
        var mapEl = $('[data-branch-map]');
        if (!mapEl || mapEl.closest('[hidden]') || typeof L === 'undefined') return;
        var b = P.branches[checked('company_location_id')];
        var noMap = $('[data-branch-nomap]');
        var hasPoint = b && b.lat !== null && b.lng !== null;
        mapEl.hidden = !hasPoint;
        if (noMap) noMap.hidden = hasPoint;
        if (!hasPoint) return;
        if (!branchMap) {
            branchMap = L.map(mapEl, { scrollWheelZoom: false });
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors'
            }).addTo(branchMap);
        }
        var icon = L.divIcon({ className: '', html: '<div class="map-pin"></div>', iconSize: [28, 28], iconAnchor: [14, 28] });
        if (branchMarker) branchMarker.setLatLng([b.lat, b.lng]);
        else branchMarker = L.marker([b.lat, b.lng], { icon: icon, title: b.name }).addTo(branchMap);
        branchMap.setView([b.lat, b.lng], 15);
        setTimeout(function () { branchMap.invalidateSize(); }, 50);
    }

    form.addEventListener('change', function (e) {
        var n = e.target.name;
        if (n === 'location_type' || n === 'address_id' || n === 'company_location_id') syncLocationPanels();
    });
    form.addEventListener('input', function (e) {
        if (['address_line', 'landmark', 'city', 'state', 'postal_code'].indexOf(e.target.name) !== -1) {
            clearError(e.target.name);
            updateSummary();
        }
    });

    function showError(field, message) {
        var box = form.querySelector('[data-error-for="' + field + '"]');
        var input = form.querySelector('[name="' + field + '"]');
        if (box) { box.textContent = message; box.hidden = false; box.id = 'err-' + field; }
        if (input) { input.classList.add('is-invalid'); input.setAttribute('aria-invalid', 'true'); input.setAttribute('aria-describedby', 'err-' + field); }
    }
    function clearError(field) {
        var box = form.querySelector('[data-error-for="' + field + '"]');
        var input = form.querySelector('[name="' + field + '"]');
        if (box) { box.textContent = ''; box.hidden = true; }
        if (input) { input.classList.remove('is-invalid'); input.removeAttribute('aria-invalid'); input.removeAttribute('aria-describedby'); }
    }

    function validateLocation() {
        if (checked('location_type') === 'company') {
            if (!checked('company_location_id')) { App.toast('Please choose a branch.', 'warning'); return false; }
            return true;
        }
        var saved = form.querySelector('input[name="address_id"]:checked');
        if (saved && saved.value) return true;
        var ok = true;
        var line = form.querySelector('[name="address_line"]').value.trim();
        var city = form.querySelector('[name="city"]').value.trim();
        if (line.length < 5) { showError('address_line', 'Enter the house / flat number, building and street.'); ok = false; } else clearError('address_line');
        if (!city) { showError('city', 'Enter the city.'); ok = false; } else clearError('city');
        if (!ok) {
            App.toast('Please complete the address.', 'warning');
            var first = form.querySelector('.is-invalid');
            if (first) first.focus();
        }
        return ok;
    }

    // ------------------------------------------------------------------ 5. review + submit
    function buildReview() {
        var list = $('[data-review]');
        var s = P.services[state.service] || {};
        var rows = [
            ['Service', s.name], ['Duration', s.duration], ['Date', state.dateLabel], ['Time', state.timeLabel],
            ['Location', (checked('location_type') === 'company' ? 'Our branch: ' : 'Your address: ') + locationText()],
            ['Total', s.price]
        ];
        list.textContent = '';
        rows.forEach(function (r) {
            var li = el('li');
            li.appendChild(el('span', null, r[0]));
            li.appendChild(el('span', null, r[1] || '—'));
            list.appendChild(li);
        });
        updateSummary();
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (current !== 'review') return next();
        var consent = form.querySelector('[name="consent"]');
        if (!consent.checked) {
            showError('consent', 'Please confirm to continue.');
            consent.focus();
            return;
        }
        clearError('consent');
        var btn = $('[data-submit]');
        btn.disabled = true;
        btn.classList.add('is-loading');
        App.request(P.urls.create, { method: 'POST', data: new FormData(form) }).then(function (res) {
            if (res.success) {
                window.location.href = res.data.redirect;
                return;
            }
            btn.disabled = false;
            btn.classList.remove('is-loading');
            App.toast(res.message || 'Sorry, the booking could not be saved. Please try again.', 'error');
            var data = res.data || {};
            Object.keys(data.fields || {}).forEach(function (f) { showError(f, data.fields[f]); });
            if (data.step === 'time') {
                state.time = state.timeLabel = '';
                timeInput.value = '';
                loadSlots();                                    // fresh times (the chosen one was taken)
            } else if (data.step === 'date') {
                loadDates();
            } else if (data.step && data.step !== 'review') {
                showStep(data.step);
            }
        });
    });

    form.addEventListener('click', function (e) {
        if (e.target.closest('[data-next]')) { e.preventDefault(); next(); }
        else if (e.target.closest('[data-back]')) { e.preventDefault(); back(); }
    });

    // ------------------------------------------------------------------ start
    syncLocationPanels();
    showStep('service', true);
    if (P.preService) {
        var radio = form.querySelector('input[name="service_id"][value="' + P.preService + '"]');
        if (radio) {
            radio.checked = true;
            chooseService(P.preService);
            loadDates(P.preDate);
        }
    }
})();
