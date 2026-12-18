/* Kay Diving — admin.
   Everything here is an enhancement: every page works with it switched off.
   Text from the database is only ever inserted with textContent. */
(() => {
  "use strict";

  // Destructive buttons ask first.
  document.addEventListener("click", (e) => {
    const el = e.target.closest("[data-confirm]");
    if (el && !window.confirm(el.getAttribute("data-confirm"))) e.preventDefault();
  });

  // Filters apply as soon as they change.
  document.addEventListener("change", (e) => {
    const el = e.target.closest("[data-autosubmit]");
    if (!el || !el.form) return;
    if (el.form.requestSubmit) el.form.requestSubmit();
    else el.form.submit();
  });

  document.querySelectorAll("[data-print]").forEach((b) => b.addEventListener("click", () => window.print()));

  // A link to copy: one tap selects all of it.
  document.querySelectorAll("[data-select]").forEach((el) => el.addEventListener("focus", () => el.select()));

  /* -------------------------------------------------------- chart tooltips --
     Value first, label second: the reader already knows which chart it is. */
  const tip = document.getElementById("tip");
  if (tip) {
    const show = (col, x, y) => {
      tip.replaceChildren();
      const value = document.createElement("strong");
      value.textContent = col.dataset.tipValue || "";
      const title = document.createElement("span");
      title.textContent = col.dataset.tipTitle || "";
      tip.append(value, title);
      if (col.dataset.tipExtra) {
        const extra = document.createElement("span");
        extra.textContent = " · " + col.dataset.tipExtra;
        tip.append(extra);
      }
      tip.hidden = false;
      const r = tip.getBoundingClientRect();
      const left = Math.min(Math.max(8, x - r.width / 2), window.innerWidth - r.width - 8);
      const top = y - r.height - 12 < 8 ? y + 16 : y - r.height - 12;
      tip.style.left = left + "px";
      tip.style.top = top + "px";
    };
    const hide = () => { tip.hidden = true; };

    document.addEventListener("pointermove", (e) => {
      const col = e.target.closest && e.target.closest(".chart__col");
      if (col) show(col, e.clientX, e.clientY); else hide();
    });
    document.addEventListener("focusin", (e) => {
      const col = e.target.closest && e.target.closest(".chart__col");
      if (!col) return;
      const r = col.getBoundingClientRect();
      show(col, r.left + r.width / 2, r.top + r.height / 3);
    });
    document.addEventListener("focusout", hide);
    window.addEventListener("scroll", hide, { passive: true });
  }

  /* ---------------------------------------------------------- price preview --
     A preview only. The server re-quotes from products.json on save. */
  const out = document.querySelector("[data-quote]");
  const data = document.getElementById("kay-prices");
  if (out && data) {
    let prices;
    try { prices = JSON.parse(data.textContent); } catch { prices = null; }
    const form = out.closest("form");
    // Label and number format come from the page, in the admin's language.
    const fmt = new Intl.NumberFormat(out.dataset.locale || "es-MX");
    const label = out.dataset.label || "";
    const update = () => {
      if (!prices || !form) return;
      const item = form.querySelector("[data-quote-item]");
      const divers = form.querySelector("[data-quote-divers]");
      const pickup = form.querySelector("[data-quote-pickup]");
      const key = item && item.value;
      const n = Math.max(1, Math.min(8, parseInt(divers && divers.value, 10) || 1));
      // Same rule as kay_unit_price(): a group price applies from two divers.
      const group = prices.group && prices.group[key];
      // Same rule as kay_three_different(): three site selects, three different cenotes.
      const picked = Array.from(form.querySelectorAll('select[name="sites[]"]'), (s) => s.value);
      const different = prices.different && prices.different[key] !== undefined
        && picked.length === 3 && picked.every(Boolean) && new Set(picked).size === 3;
      const each = different ? prices.different[key]
        : n >= 2 && group !== undefined ? group : prices.items[key];
      if (each === undefined) { out.textContent = ""; return; }
      const total = each * n + (prices.pickups[pickup && pickup.value] || 0);
      out.textContent = label + " " + fmt.format(total) + " MXN";
    };
    if (form) {
      form.addEventListener("input", update);
      form.addEventListener("change", update);
    }
    update();
  }

  /* Copy a partner's link. Kay sends these over WhatsApp one at a time, and
     selecting a long URL by hand on a phone is the step where people give up. */
  document.addEventListener("click", function (e) {
    const btn = e.target.closest && e.target.closest("[data-copy]");
    if (!btn || !navigator.clipboard) return;
    navigator.clipboard.writeText(btn.dataset.copy).then(function () {
      const was = btn.textContent;
      btn.textContent = btn.dataset.copied || was;
      setTimeout(function () { btn.textContent = was; }, 1600);
    }, function () {});
  });
})();
