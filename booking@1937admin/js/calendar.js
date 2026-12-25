/**
 * Booking calendar (calendar.php). Needs libs/fullcalendar (v6 global bundle) and window.PAGE = {eventsUrl, now}.
 * Events load through App.request (JSON {success, message, data: {events}}); filters refetch without reloading.
 * Event titles are rendered by FullCalendar as text (never HTML).
 */
(function () {
    'use strict';

    var el = document.querySelector('[data-booking-calendar]');
    if (!el || !window.FullCalendar || !window.PAGE) return;

    var filters = document.querySelector('[data-calendar-filters]');
    var narrow = window.matchMedia('(max-width: 767px)');

    var calendar = new FullCalendar.Calendar(el, {
        timeZone: 'UTC',                 // times arrive without a zone and are shown exactly as stored (Asia/Kolkata)
        now: window.PAGE.now,            // "today" = the server's today
        initialView: narrow.matches ? 'listWeek' : 'dayGridMonth',
        firstDay: 1,
        height: 'auto',
        nowIndicator: true,
        dayMaxEvents: 4,
        eventDisplay: 'block',
        slotMinTime: '06:00:00',
        scrollTime: '09:00:00',
        headerToolbar: {
            left: 'prev,next today',
            center: 'title',
            right: narrow.matches ? 'listWeek,timeGridDay' : 'dayGridMonth,timeGridWeek,timeGridDay,listWeek'
        },
        buttonText: { today: 'Today', month: 'Month', week: 'Week', day: 'Day', list: 'List' },
        eventTimeFormat: { hour: 'numeric', minute: '2-digit', meridiem: 'short' },
        noEventsContent: 'No bookings in this period',

        events: function (info, success, failure) {
            var data = { start: info.startStr, end: info.endStr };
            if (filters) {
                data.provider = filters.elements.provider.value;
                data.show = filters.elements.show.value;
            }
            App.request(window.PAGE.eventsUrl, { data: data }).then(function (res) {
                if (res.success) {
                    success(res.data.events || []);
                } else {
                    App.toast(res.message || 'The bookings could not be loaded.', 'error');
                    failure(new Error(res.message));
                }
            });
        },

        eventDidMount: function (info) {
            var p = info.event.extendedProps;
            // Native tooltip (attribute text, not HTML).
            info.el.setAttribute('title', p.code + ' · ' + p.status + '\n' + info.event.title + '\n' + p.service + ' · ' + p.location);
        }
    });
    calendar.render();

    if (filters) {
        filters.addEventListener('change', function () {
            calendar.refetchEvents();
            // Keep the provider in the address bar so the view can be shared / reloaded.
            var url = new URL(window.location.href);
            if (filters.elements.provider.value) url.searchParams.set('provider', filters.elements.provider.value);
            else url.searchParams.delete('provider');
            window.history.replaceState(null, '', url);
        });
        filters.addEventListener('submit', function (e) { e.preventDefault(); });
    }
})();
