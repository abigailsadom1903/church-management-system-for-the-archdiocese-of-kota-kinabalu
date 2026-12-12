// Scan feedback for the QR scanners (catechesis attendance, event check-in): a chime, an animated tick / cross,
// a coloured flash around the camera, and a short "just scanned" list.
//
//   ScanFeedback.unlock()                               call from the tap that opens the scanner (iPhone / iPad only
//                                                       allow sound that a tap started)
//   ScanFeedback.show(box, kind, title, sub, camEl)     kind: 'ok' | 'again' | 'bad'; plays the sound too
//   ScanFeedback.log(listEl, kind, text)                adds a line to the "just scanned" list (newest first, 5 kept)
//   ScanFeedback.soundToggle(button)                    wires a sound on / off button (remembered on this device)
//
// Text is always put in with textContent, so nothing from the server is ever read as HTML.
window.ScanFeedback = (function () {
    var ctx = null, KEY = 'scanSound', on = true;
    try { on = localStorage.getItem(KEY) !== 'off'; } catch (e) {}

    function unlock() {
        try {
            ctx = ctx || new (window.AudioContext || window.webkitAudioContext)();
            if (ctx.state === 'suspended') ctx.resume();
            var s = ctx.createBufferSource();        // a silent blip inside the tap wakes the audio up on iOS
            s.buffer = ctx.createBuffer(1, 1, 22050);
            s.connect(ctx.destination);
            s.start(0);
        } catch (e) { ctx = null; }
    }

    function tone(freq, at, dur, type, vol) {
        var t = ctx.currentTime + at, o = ctx.createOscillator(), g = ctx.createGain();
        o.type = type; o.frequency.setValueAtTime(freq, t);
        g.gain.setValueAtTime(0.0001, t);
        g.gain.exponentialRampToValueAtTime(vol, t + 0.015);
        g.gain.exponentialRampToValueAtTime(0.0001, t + dur);
        o.connect(g); g.connect(ctx.destination);
        o.start(t); o.stop(t + dur + 0.02);
    }

    function sound(kind) {
        if (navigator.vibrate) navigator.vibrate(kind === 'ok' ? 60 : kind === 'again' ? 30 : [90, 60, 90]);
        if (!on || !ctx) return;
        try {
            if (ctx.state === 'suspended') ctx.resume();
            if (kind === 'ok') { tone(880, 0, 0.18, 'sine', 0.22); tone(1318.5, 0.11, 0.32, 'sine', 0.2); }        // bright rising "ding-ding"
            else if (kind === 'again') { tone(660, 0, 0.22, 'triangle', 0.14); }                                  // one soft note
            else { tone(220, 0, 0.16, 'square', 0.07); tone(174.6, 0.17, 0.26, 'square', 0.07); }                // low "uh-oh"
        } catch (e) {}
    }

    var SVG = 'http://www.w3.org/2000/svg';
    function icon(kind) {
        var svg = document.createElementNS(SVG, 'svg');
        svg.setAttribute('viewBox', '0 0 52 52');
        svg.setAttribute('aria-hidden', 'true');
        var c = document.createElementNS(SVG, 'circle');
        c.setAttribute('cx', '26'); c.setAttribute('cy', '26'); c.setAttribute('r', '23'); c.setAttribute('class', 'sf-ring');
        svg.appendChild(c);
        var paths = kind === 'ok' ? ['M15 27 l7 7 l15 -16'] : kind === 'again' ? ['M26 15 v14', 'M26 36 v1'] : ['M18 18 l16 16', 'M34 18 l-16 16'];
        paths.forEach(function (d) {
            var p = document.createElementNS(SVG, 'path');
            p.setAttribute('d', d); p.setAttribute('class', 'sf-mark');
            svg.appendChild(p);
        });
        return svg;
    }

    var flashTimer = null;
    function show(box, kind, title, sub, camEl) {
        box.className = 'scan-result sf-' + kind;
        box.textContent = '';
        var ic = document.createElement('span'); ic.className = 'sf-ico'; ic.appendChild(icon(kind));
        var txt = document.createElement('span'); txt.className = 'sf-txt';
        var b = document.createElement('b'); b.textContent = title; txt.appendChild(b);
        if (sub) { var s = document.createElement('small'); s.textContent = sub; txt.appendChild(s); }
        box.append(ic, txt);
        box.hidden = false;
        void box.offsetWidth;            // restart the animations even when the same kind shows twice in a row
        box.classList.add('sf-play');
        if (camEl) {
            camEl.classList.remove('sf-flash-ok', 'sf-flash-again', 'sf-flash-bad');
            void camEl.offsetWidth;
            camEl.classList.add('sf-flash-' + kind);
            clearTimeout(flashTimer);
            flashTimer = setTimeout(function () { camEl.classList.remove('sf-flash-' + kind); }, 900);
        }
        sound(kind);
    }

    function log(listEl, kind, text) {
        if (!listEl) return;
        var li = document.createElement('li');
        li.className = 'sf-' + kind;
        var t = document.createElement('time');
        t.textContent = new Date().toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
        var s = document.createElement('span'); s.textContent = text;
        li.append(s, t);
        listEl.prepend(li);
        while (listEl.children.length > 5) listEl.lastElementChild.remove();
        listEl.hidden = false;
    }

    function soundToggle(btn) {
        if (!btn) return;
        function paint() { btn.setAttribute('aria-pressed', on ? 'true' : 'false'); btn.title = on ? 'Sound on (tap to mute)' : 'Sound off (tap to turn on)'; btn.classList.toggle('is-off', !on); }
        btn.addEventListener('click', function () {
            on = !on;
            try { localStorage.setItem(KEY, on ? 'on' : 'off'); } catch (e) {}
            if (on) { unlock(); sound('ok'); }
            paint();
        });
        paint();
    }

    return { unlock: unlock, show: show, log: log, soundToggle: soundToggle };
})();
