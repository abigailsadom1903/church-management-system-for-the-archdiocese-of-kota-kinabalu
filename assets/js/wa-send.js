// Buttons that end in WhatsApp (<form data-whatsapp>): the page saves first (ajax=1 -> {ok, url}), then WhatsApp opens in
// its own tab with the message written, while this page shows the result. Without JavaScript the form simply posts.
// When the form has a priest list, only a priest with a number (data-wa="1" on the option) opens a tab.
(function () {
    document.querySelectorAll('form[data-whatsapp]').forEach(function (f) {
        var back = f.getAttribute('action') + (f.dataset.whatsapp || '');   // data-whatsapp="#p12": where to return to
        f.addEventListener('submit', function (ev) {
            ev.preventDefault();
            var btn = f.querySelector('button[type=submit]'), opt = f.priest_id && f.priest_id.selectedOptions && f.priest_id.selectedOptions[0];
            if (btn.disabled) return;
            btn.disabled = true;
            // The tab has to be opened during the click, or the browser blocks it.
            var tab = !opt || opt.dataset.wa === '1' ? window.open('', '_blank') : null;
            if (tab) {   // the first send of the day starts the Cloudflare link, which takes a little while
                tab.document.title = 'Opening WhatsApp';
                tab.document.body.style.cssText = 'margin:18vh 24px;font:600 22px/1.5 system-ui,sans-serif;text-align:center;color:#4a0d6e';
                tab.document.body.textContent = 'Opening WhatsApp… The first time each day this can take up to a minute. Please keep this tab open.';
            }
            var body = new FormData(f);
            body.set('ajax', '1');
            function show() { location.href = back; if (back.indexOf('#') > -1) location.reload(); }
            fetch(f.getAttribute('action'), { method: 'POST', body: body, credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    if (d.url && !tab) { location.href = d.url; return; }   // pop-ups blocked: go there in this tab
                    if (d.url) { tab.opener = null; tab.location.href = d.url; } else if (tab) tab.close();
                    show();
                })
                .catch(function () { if (tab) tab.close(); show(); });
        });
    });
})();
