(function () {
    'use strict';
    var banner = document.getElementById('consent-banner');
    if (!banner) return;

    function cookie(name) {
        return document.cookie.split('; ').some(function (part) { return part.indexOf(name + '=') === 0; });
    }

    if (!cookie('pa_consent')) banner.hidden = false;

    banner.addEventListener('click', function (event) {
        var button = event.target.closest('[data-consent]');
        if (!button) return;
        fetch('/api/analytics/consent', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ allow: button.getAttribute('data-consent') === 'yes' })
        }).finally(function () {
            banner.hidden = true;
            location.reload();
        });
    });
})();
