/* /assets/tc-period.js v:1.3.1 d:2026-09-15 i:evs */
/* Periodevælger (htm_PeriodPicker): ét felt med en kalender, hvor der klikkes to datoer (start og slut) - flatpickr i
   "range"-tilstand. Genveje til de almindelige perioder står under kalenderen. Et valg udfylder de skjulte felter og
   sender formularen. */
(function () {
    function iso(d) { return d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0"); }
    function send(wrap, from, to) {
        wrap.querySelector('input[data-p="from"]').value = from;
        wrap.querySelector('input[data-p="to"]').value = to;
        var f = wrap.closest("form");
        if (f) { if (f.requestSubmit) f.requestSubmit(); else f.submit(); }
    }
    function init(el) {
        if (el._tcPeriod || typeof flatpickr !== "function") return;
        el._tcPeriod = true;
        var wrap = el.closest(".tc-period");
        var lang = el.dataset.lang, l10n = (flatpickr.l10ns && flatpickr.l10ns[lang]) || "default";
        // Visningsformatet følger installationens datoformat (CONF_DATE_FORMAT bruger PHP's d/m/Y - samme bogstaver i flatpickr)
        var fmt = el.dataset.datefmt || "d-m-Y";
        var presets = [];
        try { presets = JSON.parse(el.dataset.presets || "[]"); } catch (e) {}
        var def = (el.dataset.from && el.dataset.to) ? [el.dataset.from, el.dataset.to] : [];
        var fp = flatpickr(el, {
            mode: "range", dateFormat: fmt, defaultDate: def, locale: l10n, weekNumbers: true,
            parseDate: function (s) { var p = String(s).split("-"); return p.length === 3 && p[0].length === 4 ? new Date(+p[0], +p[1] - 1, +p[2]) : null; },
            onReady: function (_d, _s, inst) {
                if (def.length) el.value = inst.formatDate(new Date(def[0] + "T00:00"), fmt) + " – " + inst.formatDate(new Date(def[1] + "T00:00"), fmt);
                if (!presets.length) return;
                var box = document.createElement("div");
                box.className = "tc-period-presets";
                presets.forEach(function (p) {
                    var b = document.createElement("button");
                    b.type = "button";  b.textContent = p[0];
                    b.addEventListener("click", function () { wrap._tcPreset = true;  inst.close();  send(wrap, p[1], p[2]); });      // (lukningen må ikke sende kalenderens markering først)
                    box.appendChild(b);
                });
                inst.calendarContainer.appendChild(box);
            },
            onClose: function (sel, _s, inst) {
                if (wrap._tcPreset || !sel.length) return;
                var a = sel[0], b = sel[1] || sel[0];      // (én dato = én dag)
                el.value = inst.formatDate(a, fmt) + " – " + inst.formatDate(b, fmt);
                if (iso(a) !== el.dataset.from || iso(b) !== el.dataset.to) send(wrap, iso(a), iso(b));
            }
        });
        el.addEventListener("keydown", function (e) { if (e.key === "Enter" || e.key === " ") { e.preventDefault(); fp.open(); } });
    }
    function all() { document.querySelectorAll(".tc-period-in").forEach(init); }
    if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", all); else all();
})();
