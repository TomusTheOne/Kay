"use client";
import { useEffect, useMemo, useState } from "react";
import { PRODUCTS, PICKUPS, SCHEDULES, DEPOSIT_RATE, unitPrice, threeDifferent, type Product } from "@/content/products";
import { siteSlots, sitesLabel } from "@/content/cenotes";
import type { Dictionary } from "@/lib/i18n";
import { track } from "@/lib/analytics";

/* The name and email fields ask the browser to autofill, because filling
   those in is a kindness. This one must not: there is nothing in anyone's
   browser that is the name of the hotel that recommended Kay, so Chrome
   offers the nearest thing it has saved — a stray code, someone's postcode —
   and a password manager offers worse. Off, and the two managers that ignore
   "off" are told by name. */
const noAutofill = { "data-1p-ignore": true, "data-lpignore": "true", "data-bwignore": true } as const;

const money = (n: number) => "$" + n.toLocaleString("en-US");
const tomorrow = () => new Date(Date.now() + 864e5).toISOString().slice(0, 10);

export default function Booking({
  t, products, logistics, locale, initial,
}: {
  t: Dictionary["book"]; products: Dictionary["products"];
  logistics: Dictionary["logistics"]; locale: string;
  /** Start on this experience rather than the first. Set by an experience
      page, so someone who arrived searching for one dive does not have to
      find it again in the list. An unknown slug falls back, never throws. */
  initial?: string;
}) {
  const start = PRODUCTS.find((p) => p.slug === initial) ?? PRODUCTS[0];
  const [product, setProduct] = useState<Product>(start);
  const [dives, setDives] = useState<number>(start.options[0].dives);
  // The "three different cenotes" way of selling three dives, where offered.
  const [different, setDifferent] = useState(false);
  // The cenote picked for each dive, by position; "" until chosen.
  const [picked, setPicked] = useState<string[]>([]);
  const [date, setDate] = useState("");
  const [slot, setSlot] = useState(SCHEDULES[0].slug);
  const [slotNote, setSlotNote] = useState("");
  const [cert, setCert] = useState(t.certs[0]);
  const [divers, setDivers] = useState(2);
  const [pickup, setPickup] = useState(PICKUPS[0].slug);
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [state, setState] = useState<"idle" | "sending" | "error">("idle");
  const [error, setError] = useState("");

  const option = product.options.find((o) => o.dives === dives) ?? product.options[0];
  const pick = PICKUPS.find((p) => p.slug === pickup)!;

  /* One slot per dive, for a dive with cenotes to choose from. Kay's rule
     lives in siteSlots(): with three dives the first two are at Dos Ojos and
     only the third is chosen. booking.php checks the same rule again. */
  const isDifferent = different && !!option.threeCenotes;
  const slots = useMemo(() => siteSlots(product, option.dives, isDifferent), [product, option, isDifferent]);
  const sites = slots.map((s, i) => ("fixed" in s ? s.fixed.slug : picked[i] ?? ""));
  // With three different cenotes, a cenote twice is not that option: the
  // server would price it as the usual one, so the form will not send it.
  const sitesMissing = sites.some((s) => s === "") || (isDifferent && !threeDifferent(sites));

  /* A seasonal product refuses a date outside its months, and the endpoint
     refuses it again — but being told after the payment page has opened is
     no good, so the form says so here and will not submit. The window wraps
     the year end, which makes it a union rather than a range. */
  const outOfSeason = useMemo(() => {
    if (!product.season || !date) return false;
    const month = Number(date.slice(5, 7));
    const { fromMonth: f, toMonth: to } = product.season;
    return !(f <= to ? month >= f && month <= to : month >= f || month <= to);
  }, [product, date]);

  /* Days Kay closed in the admin. The page is static, so it asks when it
     loads; if that fails — or under `next dev`, with no PHP behind it —
     every day looks open, and booking.php still refuses a closed one. */
  /* Who sent them. Optional, and it stays optional: a required referral
     field is a field people answer at random, and Kay pays commission on
     these — a wrong name costs him money and an argument. */
  const [partners, setPartners] = useState<{ slug: string; name: string }[]>([]);
  const [ref, setRef] = useState("");
  const [refText, setRefText] = useState("");
  useEffect(() => {
    /* The URL wins over what was stored. Beacon saves ?ref= on every page so
       it survives the walk from a cenote page to the form, but both run as
       effects of the same render and neither is guaranteed to go first —
       reading the query string here means this never depends on that order,
       and a second partner's link in the same visit replaces the first. */
    let remembered = "";
    try {
      remembered = new URLSearchParams(window.location.search).get("ref")
        ?? sessionStorage.getItem("kay_ref") ?? "";
    } catch { /* no storage, or an exotic URL: the field just stays empty */ }
    fetch("/api/partners.php")
      .then((res) => (res.ok ? res.json() : null))
      .then((body) => {
        const list = Array.isArray(body?.partners) ? body.partners : [];
        setPartners(list);
        /* A link whose slug is nobody we know still counts: it is a partner
           Kay has not added yet, or a typo on a card in a lobby, and either
           way the booking should say so rather than credit no one. */
        if (!remembered) return;
        if (list.some((p: { slug: string }) => p.slug === remembered)) setRef(remembered);
        else { setRef("other"); setRefText(remembered); }
      })
      .catch(() => {
        if (remembered) { setRef("other"); setRefText(remembered); }
      });
  }, []);

  const [closedDays, setClosedDays] = useState<ReadonlySet<string>>(new Set());
  useEffect(() => {
    fetch("/api/availability.php")
      .then((res) => (res.ok ? res.json() : null))
      .then((body) => {
        if (Array.isArray(body?.closed)) setClosedDays(new Set(body.closed));
      })
      .catch(() => {});
  }, []);
  const dateClosed = date !== "" && closedDays.has(date);

  // Pickup is per booking — one van, not one seat.
  // Per diver at the size of this booking: some options are cheaper from two divers.
  const unit = useMemo(() => unitPrice(option, divers, isDifferent), [option, divers, isDifferent]);
  const total = useMemo(() => unit.usd * divers + pick.price, [unit, divers, pick]);

  /* Mercado Pago debits PESOS. Sending a diver to a checkout showing a number
     they have never seen — with a currency the page never mentioned — is how a
     booking turns into a chargeback, so the slate says it before they leave. */
  const totalMxn = useMemo(
    () => unit.mxn * divers + pick.priceMxn,
    [unit, divers, pick],
  );
  const deposit = useMemo(() => Math.round(totalMxn * DEPOSIT_RATE), [totalMxn]);

  /* Some divers would rather be done with it than carry cash to a cenote.
     The server recomputes both figures from the catalogue and only charges
     the larger one when this says exactly "full", so the worst a broken page
     can do here is take a deposit. */
  const [pay, setPay] = useState<"deposit" | "full">("deposit");
  const charge = pay === "full" ? totalMxn : deposit;

  function choose(p: Product) {
    setProduct(p);
    setDives(p.options[0].dives);   // the old size may not exist on the new product
    setDifferent(false);
    setPicked([]);                  // nor the cenotes
  }

  function chooseDives(n: number, diff = false) {
    setDives(n);
    setDifferent(diff);
    setPicked([]);                  // two dives and three follow different rules
  }

  /* The endpoint names what it refused — "date", "email", "name" — and the
     form is noValidate, so the browser never catches these first. Showing one
     message for every refusal told a diver who forgot the date that the
     payment system was down, which is both wrong and unfixable by them. */
  const reasons: Record<string, string> = {
    date: t.errDate, "date-past": t.errDatePast, sites: t.errSites,
    email: t.errEmail, name: t.errName, "out-of-season": t.errSeason,
    "date-unavailable": t.dateClosed,
  };

  async function submit(e: React.FormEvent) {
    e.preventDefault();
    if (outOfSeason || dateClosed) return;
    if (sitesMissing) {
      setError(t.errSites);
      setState("error");
      return;
    }
    setState("sending");
    try {
      const res = await fetch("/api/booking.php", {
        method: "POST",
        headers: { "content-type": "application/json" },
        body: JSON.stringify({
          product: product.slug, option: option.dives, pay, ...(slots.length ? { sites } : {}),
          date, slot, slotNote,
          cert, divers, pickup, name, email, locale,
          ref: ref === "other" ? "" : ref, refText: ref === "other" ? refText : "",
        }),
      });
      if (!res.ok) {
        const body = await res.json().catch(() => ({}));
        // Anything unrecognised is a real fault on our side, not theirs.
        setError(reasons[body?.error] ?? t.error);
        setState("error");
        return;
      }
      const { checkoutUrl } = await res.json();
      /* The last thing this site sees before Mercado Pago takes over. Paired
         with the pageview /booking/thanks/ produces on the way back, it turns
         two unrelated counts into a funnel: looked, opened a checkout, paid.
         What was booked, never who booked it. Bounded at 400 ms, and it
         resolves whatever happens, so the redirect below always runs. */
      await track("checkout-opened", {
        pay,
        product: product.slug, dives: option.dives, divers,
        // What is actually being charged, not always the deposit any more.
        depositMxn: charge, locale,
      });
      // Mercado Pago hosts the card form: no card data ever touches this site.
      window.location.assign(checkoutUrl);
    } catch {
      setError(t.error);
      setState("error");
    }
  }

  const fmtDate = date
    ? new Date(date + "T00:00:00").toLocaleDateString(locale === "en" ? "en-GB" : locale,
        { day: "2-digit", month: "short", year: "numeric" })
    : "—";

  const sizeLabel = (n: number) =>
    n === 0 ? products.halfDay : `${n} ${n === 1 ? products.dive : products.dives}`;

  const slotLabel = (s: (typeof SCHEDULES)[number]) =>
    s.start ? `${s.start}–${s.end}` : t.timeOther;

  /* Steps are numbered as they appear, so a product that skips one (a single
     option, no cenotes to pick) still reads 01, 02, 03 without a gap. */
  const steps = [
    "s1", ...(product.options.length > 1 ? ["s2"] : []), ...(slots.length ? ["sSites"] : []),
    "s3", "s4", "s5", "s6", "s7", "s8", "s9", "s10",
  ];
  const step = (key: string) =>
    t[key].replace(/^\d+/, String(steps.indexOf(key) + 1).padStart(2, "0"));

  return (
    <div className="slate-wrap">
      <form className="book" onSubmit={submit} noValidate>
        <div className="book__form">
          <div className="fgroup">
            <span className="flabel">{step("s1")}</span>
            <div className="pills" role="radiogroup" aria-label={t.s1}>
              {PRODUCTS.map((p) => (
                <label className="pill" key={p.slug}>
                  <input type="radio" name="product" checked={product.slug === p.slug}
                         onChange={() => choose(p)} />
                  <span>{products.items[p.slug].name}</span>
                </label>
              ))}
            </div>
          </div>

          {product.options.length > 1 && (
            <div className="fgroup">
              <span className="flabel">{step("s2")}</span>
              <div className="pills" role="radiogroup" aria-label={t.s2}>
                {product.options.flatMap((o) => [
                  <label className="pill" key={o.dives}>
                    <input type="radio" name="option" checked={dives === o.dives && !isDifferent}
                           onChange={() => chooseDives(o.dives)} />
                    <span>{sizeLabel(o.dives)} · ${o.price}</span>
                  </label>,
                  ...(o.threeCenotes ? [
                    <label className="pill" key={`${o.dives}-different`}>
                      <input type="radio" name="option" checked={dives === o.dives && isDifferent}
                             onChange={() => chooseDives(o.dives, true)} />
                      <span>{products.threeCenotes} · ${o.threeCenotes.price}</span>
                    </label>,
                  ] : []),
                ])}
              </div>
            </div>
          )}

          {slots.length > 0 && (
            <div className="fgroup">
              <span className="flabel">{step("sSites")}</span>
              <div className="divesites">
                {slots.map((s, i) => {
                  const n = t.siteDive.replace("{n}", String(i + 1));
                  return (
                    <label className="divesite" key={i}>
                      <span className="divesite__n">{n}</span>
                      {"fixed" in s ? (
                        <span className="divesite__fixed">{s.fixed.name}</span>
                      ) : (
                        <select className="field" value={picked[i] ?? ""} aria-label={n}
                                onChange={(e) => setPicked((prev) => {
                                  const next = [...prev];
                                  next[i] = e.target.value;
                                  return next;
                                })}>
                          <option value="" disabled>{t.sitePick}</option>
                          {s.choices.map((c) => (
                            <option key={c.slug} value={c.slug}
                                    disabled={isDifferent && sites.some((x, j) => j !== i && x === c.slug)}>
                              {c.name}{c.level === "advanced" ? ` · ${t.siteDeep}` : ""}
                            </option>
                          ))}
                        </select>
                      )}
                    </label>
                  );
                })}
              </div>
              {slots.some((s) => "fixed" in s) && <p className="divesites__note">{t.siteBase}</p>}
              {isDifferent && <p className="divesites__note">{t.siteDifferent}</p>}
            </div>
          )}

          <div className="row2">
            <div className="fgroup">
              <label className="flabel" htmlFor="date">{step("s3")}</label>
              <input className="field" type="date" id="date" min={tomorrow()}
                     value={date} onChange={(e) => setDate(e.target.value)} />
            </div>
            <div className="fgroup">
              <label className="flabel" htmlFor="slot">{step("s4")}</label>
              <select className="field" id="slot" value={slot} onChange={(e) => setSlot(e.target.value)}>
                {SCHEDULES.map((s) => <option key={s.slug} value={s.slug}>{slotLabel(s)}</option>)}
              </select>
            </div>
          </div>

          {slot === "other" && (
            <div className="fgroup">
              <label className="flabel" htmlFor="slotnote">{t.timeOther}</label>
              <input className="field" id="slotnote" value={slotNote}
                     onChange={(e) => setSlotNote(e.target.value)} placeholder="10:30?" />
            </div>
          )}

          <div className="row2">
            <div className="fgroup">
              <label className="flabel" htmlFor="cert">{step("s5")}</label>
              <select className="field" id="cert" value={cert} onChange={(e) => setCert(e.target.value)}>
                {t.certs.map((c) => <option key={c}>{c}</option>)}
              </select>
            </div>
            <div className="fgroup">
              <span className="flabel">{step("s6")}</span>
              <div className="step">
                <button type="button" aria-label="−" onClick={() => setDivers((n) => Math.max(1, n - 1))}>−</button>
                <output>{divers}</output>
                <button type="button" aria-label="+" onClick={() => setDivers((n) => Math.min(8, n + 1))}>+</button>
              </div>
            </div>
          </div>

          <div className="fgroup">
            <span className="flabel">{step("s7")}</span>
            <div className="pills" role="radiogroup" aria-label={t.s7}>
              {PICKUPS.map((p) => (
                <label className="pill" key={p.slug}>
                  <input type="radio" name="pickup" checked={pickup === p.slug}
                         onChange={() => setPickup(p.slug)} />
                  <span>
                    {logistics.pickups[p.slug].name}
                    {p.price ? ` · +$${p.price}` : ""}
                  </span>
                </label>
              ))}
            </div>
          </div>

          <div className="row2">
            <div className="fgroup">
              <label className="flabel" htmlFor="name">{step("s8")}</label>
              <input className="field" id="name" autoComplete="name" placeholder={t.namePh}
                     value={name} onChange={(e) => setName(e.target.value)} />
            </div>
            <div className="fgroup">
              <label className="flabel" htmlFor="mail">{step("s9")}</label>
              <input className="field" id="mail" type="email" autoComplete="email" placeholder={t.mailPh}
                     value={email} onChange={(e) => setEmail(e.target.value)} />
            </div>
          </div>

          {/* With no partner list — the request failed, or none is set up —
              this is a plain text box. Never nothing: word of mouth is worth
              knowing about even when there is no one to pay. */}
          <div className="fgroup">
            <label className="flabel" htmlFor="ref">{step("s10")}</label>
            {partners.length > 0 ? (
              <select className="field" id="ref" value={ref} autoComplete="off" {...noAutofill}
                      onChange={(e) => setRef(e.target.value)}>
                <option value="">{t.refNone}</option>
                {partners.map((p) => <option key={p.slug} value={p.slug}>{p.name}</option>)}
                <option value="other">{t.refOther}</option>
              </select>
            ) : (
              <input className="field" id="ref" placeholder={t.refPh} autoComplete="off" spellCheck={false} {...noAutofill}
                     value={refText} onChange={(e) => { setRefText(e.target.value); setRef("other"); }} />
            )}
            {partners.length > 0 && ref === "other" && (
              <input className="field" style={{ marginTop: ".6rem" }} aria-label={t.refOther}
                     placeholder={t.refPh} value={refText} autoComplete="off" spellCheck={false} {...noAutofill}
                     onChange={(e) => setRefText(e.target.value)} />
            )}
            <p className="divesites__note">{t.refNote}</p>
          </div>
        </div>

        <aside className="slate" aria-live="polite">
          <div className="slate__hd">
            <span className="slate__ttl">{t.slate}</span>
            <span className="slate__stamp">{t.stamp}</span>
          </div>
          <div className="slate__rows">
            <Row k={t.rProduct} v={products.items[product.slug].name} sm />
            <Row k={t.rOption}  v={isDifferent ? products.threeCenotes : sizeLabel(option.dives)} />
            {slots.length > 0 && (
              <Row k={t.rSites} v={sitesMissing ? "—" : sitesLabel(sites)} sm />
            )}
            <Row k={t.rDate}    v={fmtDate} />
            <Row k={t.rTime}    v={slotLabel(SCHEDULES.find((s) => s.slug === slot)!)} sm />
            {/* "Half day" only fits the snorkel tour. A dive whose depth Kay has
                not given yet shows a dash rather than borrowing that label. */}
            <Row k={t.rDepth}   v={product.maxDepthM ? `${product.maxDepthM} m`
                                   : product.kind === "snorkel" ? t.halfDayLabel : "—"} />
            {product.season && <Row k={t.rSeason} v={products.seasonValue[product.slug]} sm />}
            <Row k={t.rLevel}   v={products.level[product.level]} sm />
            <Row k={t.rDivers}  v={String(divers)} />
            <Row k={t.rPickup}  v={logistics.pickups[pickup].name} sm />
          </div>
          <div className="slate__total">
            {/* The currency is spelled out because a peso figure sits directly
                below it: "$280" over "$1,380 MXN" reads like the deposit costs
                more than the dive. */}
            <span className="k">{t.rTotal}</span>
            <span className="v">{money(total)}<i>USD</i></span>
          </div>
          <div className="pay" role="radiogroup" aria-label={t.payLabel}>
            {([
              ["deposit", t.payDeposit.replace("{percent}", String(Math.round(DEPOSIT_RATE * 100))), deposit],
              ["full", t.payFull, totalMxn],
            ] as const).map(([key, label, amount]) => (
              <label className="pay__opt" key={key} data-on={pay === key || undefined}>
                <input type="radio" name="pay" checked={pay === key}
                       onChange={() => setPay(key)} />
                <span className="pay__k">{label}</span>
                <span className="pay__v">{money(amount)} MXN</span>
              </label>
            ))}
          </div>
          <p className="slate__fine">
            {pay === "full" ? t.payFullNote : t.payDepositNote}
          </p>
          <p className="slate__fine">{t.fine}</p>
          {/* Said before the deposit, not only after it: a diver without the
              card the dive needs should not pay to find that out on the day. */}
          {product.level !== "none" && <p className="slate__fine">{t.certNote}</p>}
          {outOfSeason && (
            <p className="slate__fine" role="alert" style={{ color: "var(--turq)" }}>
              {t.outOfSeason.replace("{season}", products.seasonValue[product.slug])}
            </p>
          )}
          {dateClosed && (
            <p className="slate__fine" role="alert" style={{ color: "var(--turq)" }}>
              {t.dateClosed}
            </p>
          )}
          {state === "error" && (
            <p className="slate__fine" role="alert" style={{ color: "var(--turq)" }}>
              {error || t.error}
            </p>
          )}
          <button className="btn btn--lit" type="submit"
                  disabled={state === "sending" || outOfSeason || dateClosed}>
            {state === "sending" ? t.submitting : t.submit}
          </button>
        </aside>
      </form>
    </div>
  );
}

function Row({ k, v, sm }: { k: string; v: string; sm?: boolean }) {
  return (
    <div className="srow">
      <span className="srow__k">{k}</span>
      <span className={"srow__v" + (sm ? " sm" : "")}>{v}</span>
    </div>
  );
}
