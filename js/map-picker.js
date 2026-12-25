/**
 * Map picker (Leaflet + OpenStreetMap). Used by admin locations now and the customer booking form later.
 * Needs libs/leaflet/leaflet.css + leaflet.js loaded before this file.
 *
 * Markup:
 *   <div data-map-picker data-lat-input="#latitude" data-lng-input="#longitude"
 *        data-fill='{"address":"#address_line","city":"#city","state":"#state","postcode":"#postal_code"}'
 *        data-country="in">
 *     <div class="map-search">
 *       <input class="form-control" type="search" data-map-query placeholder="Search address">
 *       <button class="btn" type="button" data-map-search>Search</button>
 *       <button class="btn" type="button" data-map-locate>My location</button>
 *     </div>
 *     <ul class="map-results" data-map-results></ul>
 *     <div class="map-picker" data-map></div>
 *   </div>
 *
 * Click the map or drag the pin to set the coordinates; typing coordinates moves the pin.
 * If the picker starts hidden (wizard step), dispatch new Event('map-picker:refresh') on the root once it is shown.
 * Search uses OpenStreetMap Nominatim (free, no key, max ~1 request/second — we only search on demand).
 * Optional data-geocode-url="…/ajax/geocode.php": search through our own server instead (customer pages — the
 * customer's IP is not sent to a third party; the server identifies the app and rate-limits). It returns
 * {success, message, data: {results: [...]}} with the same items as Nominatim.
 */
(function () {
    'use strict';

    var DEFAULT_CENTER = [20.5937, 78.9629];   // India
    var NOMINATIM = 'https://nominatim.openstreetmap.org/search';

    function $(sel) { return sel ? document.querySelector(sel) : null; }

    function initPicker(root) {
        if (typeof L === 'undefined') return;
        var latInput = $(root.dataset.latInput);
        var lngInput = $(root.dataset.lngInput);
        var fill = {};
        try { fill = JSON.parse(root.dataset.fill || '{}'); } catch (e) { fill = {}; }
        var mapEl = root.querySelector('[data-map]');
        var query = root.querySelector('[data-map-query]');
        var results = root.querySelector('[data-map-results]');
        var searchBtn = root.querySelector('[data-map-search]');
        var locateBtn = root.querySelector('[data-map-locate]');

        var startLat = parseFloat(latInput && latInput.value);
        var startLng = parseFloat(lngInput && lngInput.value);
        var hasStart = isFinite(startLat) && isFinite(startLng);

        var map = L.map(mapEl, { scrollWheelZoom: false }).setView(hasStart ? [startLat, startLng] : DEFAULT_CENTER, hasStart ? 16 : 5);
        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a> contributors'
        }).addTo(map);
        map.on('focus', function () { map.scrollWheelZoom.enable(); });
        map.on('blur', function () { map.scrollWheelZoom.disable(); });

        var icon = L.divIcon({ className: '', html: '<div class="map-pin"></div>', iconSize: [28, 28], iconAnchor: [14, 28] });
        var marker = null;

        function setPoint(lat, lng, zoom) {
            lat = Math.round(lat * 1e7) / 1e7;
            lng = Math.round(lng * 1e7) / 1e7;
            if (!marker) {
                marker = L.marker([lat, lng], { draggable: true, icon: icon, keyboard: true, title: 'Selected location' }).addTo(map);
                marker.on('dragend', function () {
                    var p = marker.getLatLng();
                    setPoint(p.lat, p.lng);
                });
            } else {
                marker.setLatLng([lat, lng]);
            }
            if (latInput) latInput.value = lat.toFixed(7);
            if (lngInput) lngInput.value = lng.toFixed(7);
            if (zoom) map.setView([lat, lng], zoom);
        }

        if (hasStart) setPoint(startLat, startLng);
        map.on('click', function (e) { setPoint(e.latlng.lat, e.latlng.lng); });

        function onCoordsTyped() {
            var lat = parseFloat(latInput.value), lng = parseFloat(lngInput.value);
            if (isFinite(lat) && isFinite(lng) && lat >= -90 && lat <= 90 && lng >= -180 && lng <= 180) {
                setPoint(lat, lng, Math.max(map.getZoom(), 14));
            }
        }
        if (latInput && lngInput) {
            latInput.addEventListener('change', onCoordsTyped);
            lngInput.addEventListener('change', onCoordsTyped);
        }

        function fillAddress(addr) {
            if (!addr) return;
            var parts = [addr.house_number, addr.road || addr.pedestrian, addr.neighbourhood || addr.suburb].filter(Boolean);
            var line = parts.filter(function (p, i) { return parts.indexOf(p) === i; }).join(', ');   // no repeated names
            var values = {
                address: line,
                city: addr.city || addr.town || addr.village || addr.county || '',
                state: addr.state || '',
                postcode: addr.postcode || ''
            };
            Object.keys(fill).forEach(function (key) {
                var input = $(fill[key]);
                if (input && values[key]) input.value = values[key];
            });
        }

        function showResults(items) {
            results.innerHTML = '';
            if (!items.length) {
                var li = document.createElement('li');
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.disabled = true;
                btn.textContent = 'No places found. Try a different search, or click on the map.';
                li.appendChild(btn);
                results.appendChild(li);
                return;
            }
            items.forEach(function (item) {
                var li = document.createElement('li');
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.textContent = item.display_name;            // textContent: never inject HTML
                btn.addEventListener('click', function () {
                    setPoint(parseFloat(item.lat), parseFloat(item.lon), 17);
                    fillAddress(item.address);
                    results.innerHTML = '';
                });
                li.appendChild(btn);
                results.appendChild(li);
            });
        }

        function search() {
            var q = (query.value || '').trim();
            if (q.length < 3) {
                App.toast('Type at least 3 characters to search.', 'warning');
                return;
            }
            searchBtn.disabled = true;
            searchBtn.classList.add('is-loading');
            var params = new URLSearchParams({ q: q, format: 'jsonv2', addressdetails: '1', limit: '5' });
            if (root.dataset.country) params.set('countrycodes', root.dataset.country);
            var proxy = root.dataset.geocodeUrl;
            var url = proxy ? proxy + (proxy.indexOf('?') === -1 ? '?' : '&') + params.toString() : NOMINATIM + '?' + params.toString();
            var headers = proxy ? { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } : { 'Accept': 'application/json' };
            fetch(url, { headers: headers, credentials: 'same-origin' })
                .then(function (r) { return r.json().catch(function () { throw new Error('HTTP ' + r.status); }); })
                .then(function (json) {
                    if (Array.isArray(json)) return showResults(json);              // Nominatim directly
                    if (json && json.success) return showResults((json.data && json.data.results) || []);
                    App.toast((json && json.message) || 'Address search is unavailable right now. Click on the map instead.', 'error');
                })
                .catch(function () { App.toast('Address search is unavailable right now. Click on the map instead.', 'error'); })
                .finally(function () { searchBtn.disabled = false; searchBtn.classList.remove('is-loading'); });
        }

        if (searchBtn && query) {
            searchBtn.addEventListener('click', search);
            query.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); search(); }   // don't submit the surrounding form
            });
        }

        if (locateBtn) {
            if (!navigator.geolocation) {
                locateBtn.hidden = true;
            } else {
                locateBtn.addEventListener('click', function () {
                    locateBtn.disabled = true;
                    navigator.geolocation.getCurrentPosition(function (pos) {
                        setPoint(pos.coords.latitude, pos.coords.longitude, 17);
                        locateBtn.disabled = false;
                    }, function () {
                        App.toast('Could not get your location. Allow location access or search instead.', 'error');
                        locateBtn.disabled = false;
                    }, { enableHighAccuracy: true, timeout: 10000 });
                });
            }
        }

        // The map may be created while hidden/resizing; recalculate its size once the layout settles.
        setTimeout(function () { map.invalidateSize(); }, 200);
        // Pages that show the picker later (e.g. a wizard step) fire this event once it is visible.
        root.addEventListener('map-picker:refresh', function () { map.invalidateSize(); });
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('[data-map-picker]').forEach(initPicker);
    });
})();
