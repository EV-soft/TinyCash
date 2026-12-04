/* /assets/tc-foot.js v:1.3.2 d:2026-12-02 i:evs */
/* sysAlert/sysPrompt, tooltip (data-hint), tabelsøgning og fold af kort - indlæses af htm_Footer() efter dialog-elementerne. */
    function sysAlert(message, title = "TinyCash") {
        var modal = document.getElementById("custom-alert");
        if (modal) {
            document.getElementById("custom-alert-title").innerText = title;
            document.getElementById("custom-alert-text").innerText = message;
            modal.style.display = "flex";
        }
    }

    function closeAlert() {
        var modal = document.getElementById("custom-alert");
        if (modal) modal.style.display = "none";
    }

    var _sysPromptCallback = null;
    function sysPrompt(message, callback, title = "TinyCash", defaultValue = "") {     /* (message was never shown - only the title) */
        var modal = document.getElementById("custom-prompt");
        if (!modal) { callback(window.prompt(message, defaultValue)); return; }
        document.getElementById("custom-prompt-title").innerText = title;
        document.getElementById("custom-prompt-text").innerText = message || "";
        var input = document.getElementById("custom-prompt-input");
        input.value = defaultValue || "";
        _sysPromptCallback = callback;
        modal.style.display = "flex";
        setTimeout(function() { input.focus(); input.select(); }, 50);
    }

    function _sysPromptConfirm() {
        var input = document.getElementById("custom-prompt-input");
        var val = input.value;
        document.getElementById("custom-prompt").style.display = "none";
        if (_sysPromptCallback) _sysPromptCallback(val);
    }

    function _sysPromptCancel() {
        document.getElementById("custom-prompt").style.display = "none";
        if (_sysPromptCallback) _sysPromptCallback(null);
    }

    document.addEventListener("keydown", function(e) {
        var modal = document.getElementById("custom-prompt");
        if (modal && modal.style.display === "flex") {
            if (e.key === "Enter") { e.preventDefault(); _sysPromptConfirm(); }
            else if (e.key === "Escape") { e.preventDefault(); _sysPromptCancel(); }
        }
    });

    // Tippen må indeholde formatering (<br>, <b> ...), men ikke andet: attributten afkodes af browseren, så tekst fra
    // databasen eller en ekstern tjeneste (mailfejl, webbutikkens svar) blev før til rigtig HTML - fx <img onerror=...>
    var TC_HINT_TAGS = {BR:1, B:1, STRONG:1, I:1, EM:1, U:1, SMALL:1, SPAN:1, CODE:1, UL:1, OL:1, LI:1, P:1, DIV:1};
    function tcHintSafe(html) {
        var tpl = document.createElement("template");      // (inaktiv: scripts kører ikke, billeder hentes ikke)
        tpl.innerHTML = html;
        tpl.content.querySelectorAll("*").forEach(function(el) {
            if (!TC_HINT_TAGS[el.tagName]) { el.replaceWith(document.createTextNode(el.textContent)); return; }
            Array.from(el.attributes).forEach(function(a) {
                if (a.name !== "style" && a.name !== "class") el.removeAttribute(a.name);
                else if (/url\s*\(|expression/i.test(a.value)) el.removeAttribute(a.name);
            });
        });
        return tpl.innerHTML;
    }
    (function() {
        const hb = document.getElementById("tc-hint");
        document.addEventListener("mouseover", function(e) {
            const t = e.target.closest("[data-hint]");
            if (t && hb) { hb.innerHTML = tcHintSafe(t.getAttribute("data-hint")); hb.style.display = "block"; }
        });
        document.addEventListener("mousemove", function(e) {
            if (hb && hb.style.display === "block") {
                let x = e.clientX + 20, y = e.clientY + 20;
                if (x + hb.offsetWidth > window.innerWidth) x = e.clientX - hb.offsetWidth - 20;
                if (y + hb.offsetHeight > window.innerHeight) y = e.clientY - hb.offsetHeight - 20;
                hb.style.left = x + "px"; hb.style.top = y + "px";
            }
        });
        document.addEventListener("mouseout", function(e) { if (hb) hb.style.display = "none"; });
    })();
    function filterTable(id) {
        const input = document.getElementById(id + "_search"); if(!input) return;
        const filter = input.value.toUpperCase();
        const table = document.getElementById(id); if(!table) return;
        const tr = table.getElementsByTagName("tr");
        for (let i = 1; i < tr.length; i++) {
            let found = false, td = tr[i].getElementsByTagName("td");
            for (let j = 0; j < td.length; j++) {
                if (td[j] && (td[j].textContent || td[j].innerText).toUpperCase().indexOf(filter) > -1) { found = true; break; }
            }
            tr[i].style.display = found ? "" : "none";
        }
    }
    function clearSearch(id) { const i = document.getElementById(id + "_search"); if(i){ i.value = ""; filterTable(id); i.focus(); } }
    // "Vælg alle" i en tabel med søgefelt markerer kun de rækker, søgningen viser - ellers fik fx alle forfaldne kunder en
    // rykker, når listen var filtreret til én. Fravalg gælder alle, så en skjult markering ikke sendes med.
    function tcCheckAll(selector, checked) {
        document.querySelectorAll(selector).forEach(function(cb) {
            var tr = cb.closest("tr");
            if (!checked || !tr || tr.style.display !== "none") cb.checked = checked;
        });
    }
    // Fold/luk-ikon for htm_Card_(fold: true) - se inc/php2htm.lib.php.
    function toggleCard(id, btn) {
        const el = document.getElementById(id);
        if (!el) return;
        const opening = el.style.display === "none";
        el.style.display = opening ? "" : "none";
        if (btn) { btn.classList.toggle("fa-chevron-down", opening); btn.classList.toggle("fa-chevron-right", !opening); }
        // Skillelinjen under titel-rækken følger fold-tilstanden (som htm_Card_() i php2htm.lib.php).
        const caption = document.getElementById(id + "_caption");
        if (caption) {
            caption.style.borderBottom = opening ? "2px solid var(--color-primary)" : "none";
            // Afstanden under caption'en hører til linjen og følger den.
            caption.style.marginBottom = opening ? "15px" : "0";
            caption.style.paddingBottom = opening ? "10px" : "0";
        }
        updateToggleAllCardsButton();
    }
    // htm_Card_() tegner et ens "fold alle"-ikon på hvert foldbart kort (.tc-toggle-all-icon i .tc-toggle-all-wrap) -
    // de styres samlet herfra, så de altid viser samme retning og hint.
    function toggleAllCards(el) {
        const icons = document.querySelectorAll(".tc-fold-icon");
        const anyClosed = Array.from(icons).some(i => i.classList.contains("fa-chevron-right"));
        icons.forEach(icon => {
            const isClosed = icon.classList.contains("fa-chevron-right");
            if (anyClosed === isClosed) { toggleCard(icon.id.replace(/_icon$/, ""), icon); }
        });
        // toggleCard() kalder allerede updateToggleAllCardsButton() for os pr.
        // kort - ingen grund til at gøre det igen her.
    }
    function updateToggleAllCardsButton() {
        const wraps = document.querySelectorAll(".tc-toggle-all-wrap");
        if (!wraps.length) return;
        const icons = document.querySelectorAll(".tc-fold-icon");
        if (icons.length < 3) { wraps.forEach(w => w.style.display = "none"); return; }
        const anyClosed = Array.from(icons).some(i => i.classList.contains("fa-chevron-right"));
        wraps.forEach(wrap => {
            wrap.style.display = "";
            const icon = wrap.querySelector(".tc-toggle-all-icon");
            if (anyClosed) {
                icon.className = "fa-solid fa-angles-down tc-toggle-all-icon";
                wrap.setAttribute("data-hint", wrap.dataset.expandHint);
            } else {
                icon.className = "fa-solid fa-angles-up tc-toggle-all-icon";
                wrap.setAttribute("data-hint", wrap.dataset.collapseHint);
            }
        });
    }
    // Ikonerne renderes som en del af hvert korts caption-række, allerede
    // skrevet FØR dette <script>-blok (kortene ligger i selve sidens
    // brødtekst) - men vi venter alligevel til hele siden er færdigparset,
    // så det er robust uanset hvor på siden et givet kort ligger.
    document.addEventListener("DOMContentLoaded", updateToggleAllCardsButton);
    // Gå til top/midt/bund: vises, når siden kan rulles mere end 300px (ikke først efter man er begyndt at rulle)
    window.tcGoTo = function (f) {
        const h = document.documentElement.scrollHeight - window.innerHeight;
        window.scrollTo({top: Math.max(0, Math.round(h * f)), behavior: 'smooth'});
    };
    const tcGotoShow = function () {
        const btn = document.getElementById("fab-scroll-top");
        if (btn) btn.style.display = (document.documentElement.scrollHeight - window.innerHeight > 300) ? "flex" : "none";
    };
    window.onscroll = tcGotoShow;
    window.addEventListener("resize", tcGotoShow);
    window.addEventListener("load", tcGotoShow);
    document.addEventListener("DOMContentLoaded", tcGotoShow);
    // (siden bliver også længere/kortere uden at rulle - et kort foldes ud, en tabel filtreres)
    if (window.ResizeObserver) document.addEventListener("DOMContentLoaded", function () { new ResizeObserver(tcGotoShow).observe(document.body); });
