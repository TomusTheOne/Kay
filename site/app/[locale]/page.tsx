import { notFound } from "next/navigation";
import { isLocale, getDictionary, pathFor, mapCopy, LIVE_LOCALES } from "@/lib/i18n";
import { PRODUCTS, ALWAYS_INCLUDED, GALLERY, PICKUPS, SCHEDULES, SHOP,
         CONTENT_UPDATED, FROM_USD, SNORKEL_USD } from "@/content/products";
import Surface from "@/components/Surface";
import Gauge from "@/components/Gauge";
import Reveals from "@/components/Reveals";
import Booking from "@/components/Booking";
import { Visit, Ruins } from "@/components/Places";
import { experiencesFor } from "@/lib/exp";
import Reviews, { ReviewScore } from "@/components/Reviews";
import Plate from "@/components/Plate";
import GalleryVideo from "@/components/GalleryVideo";
import Footer from "@/components/Footer";
import CenoteMap from "@/components/CenoteMap";
import { GUIDE_PUBLISHED } from "@/content/cenotes";

const Arrow = () => (
  <svg width="14" height="8" viewBox="0 0 14 8" fill="none" aria-hidden="true">
    <path d="M1 4h11M9 1l3 3-3 3" stroke="currentColor" strokeWidth="1.4"
          strokeLinecap="round" strokeLinejoin="round" />
  </svg>
);

export default async function Home({ params }: { params: Promise<{ locale: string }> }) {
  const { locale } = await params;
  if (!isLocale(locale)) notFound();
  const t = await getDictionary(locale);

  /* The gallery is data-driven: empty it in products.json and the section and
     its nav entry disappear together, rather than leaving a link to nothing. */
  const nav = [
    { href: "#about", label: t.nav.about },
    { href: "#products", label: t.nav.products },
    ...(GUIDE_PUBLISHED ? [{ href: pathFor(locale, "/cenotes/"), label: t.nav.cenotes }] : []),
    { href: "#included", label: t.nav.included },
    { href: "#logistics", label: t.nav.logistics },
    ...(GALLERY.length ? [{ href: "#gallery", label: t.nav.gallery }] : []),
    { href: "#visit", label: t.nav.visit },
    { href: "#ruins", label: t.nav.ruins },
    { href: "#faq", label: t.nav.faq },
  ];

  const cheapest = Math.min(...PRODUCTS.flatMap((p) => p.options.map((o) => o.price)));

  /** Every include line on the page, in menu order, without duplicates. */
  const includeKeys = [
    ...ALWAYS_INCLUDED,
    ...[...new Set(PRODUCTS.flatMap((p) => p.extraIncludes ?? []))],
  ];

  /* ------------------------------------------------------------ structured data
     One graph, cross-linked by @id, so Google reads a business that sells six
     things on a page in three languages — rather than three unrelated blobs. */
  const url = `${SHOP.domain}${pathFor(locale)}`;
  const dearest = Math.max(...PRODUCTS.flatMap((p) => p.options.map((o) => o.price)));
  // The same sentence the <head> carries, with the same price out of the
  // catalogue: the structured data and the meta tag must never disagree.
  const description = t.meta.description.replace("{from}", String(FROM_USD));
  // Which experiences have a page of their own in this language.
  const hasPage = new Set(await experiencesFor(locale));
  /* Google warns on an Offer with no expiry. A year from the last content
     change is honest: past that the prices genuinely need rechecking. */
  const priceValidUntil = new Date(
    new Date(CONTENT_UPDATED).setFullYear(new Date(CONTENT_UPDATED).getFullYear() + 1),
  ).toISOString().slice(0, 10);

  const ld = {
    "@context": "https://schema.org",
    "@graph": [
      {
        "@type": "WebSite",
        "@id": `${SHOP.domain}/#website`,
        url: SHOP.domain,
        name: "Kay Diving Tulum",
        inLanguage: locale,
        publisher: { "@id": `${SHOP.domain}/#business` },
      },
      {
        "@type": "WebPage",
        "@id": `${url}#page`,
        url,
        name: t.meta.title,
        description,
        inLanguage: locale,
        isPartOf: { "@id": `${SHOP.domain}/#website` },
        about: { "@id": `${SHOP.domain}/#business` },
        primaryImageOfPage: `${SHOP.domain}/assets/og/v2/${locale}.jpg`,
      },
      {
        "@type": "SportsActivityLocation",
        "@id": `${SHOP.domain}/#business`,
        name: "Kay Diving",
        description,
        url: `${SHOP.domain}${pathFor(locale)}`,
        telephone: SHOP.phone,
        email: SHOP.email,
        priceRange: `$${cheapest}–$${dearest}`,
        currenciesAccepted: "USD, MXN",
        paymentAccepted: "Cash, Credit Card",
        image: [
          `${SHOP.domain}/assets/og/v2/${locale}.jpg`,
          `${SHOP.domain}/assets/photos/hero.webp`,
        ],
        // Kay Diving has no shop a diver can walk into: the day starts at a
        // meeting point and goes to the water. So the address stays at the
        // level that is true — the town — and there is no GeoCoordinates
        // pin, because a pin says "we are here, come in" and nobody is.
        // areaServed is the honest shape for a business that travels to its
        // customers, and it is what Google asks for in that case.
        address: { "@type": "PostalAddress", addressLocality: "Tulum",
                   addressRegion: "Quintana Roo", addressCountry: "MX" },
        areaServed: SHOP.areaServed.map((name: string) => ({ "@type": "Place", name })),
        knowsLanguage: LIVE_LOCALES as unknown as string[],
        // Every day, 08:00 to 22:00. Not the dive hours — a cenote day is out
        // by early afternoon — but the hours someone can reach Kay, which is
        // what this field answers and what decides whether Google shows the
        // profile to a person searching at nine at night.
        openingHoursSpecification: {
          "@type": "OpeningHoursSpecification",
          dayOfWeek: ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"],
          opens: SHOP.opens,
          closes: SHOP.closes,
        },
        // The listing and the site are the same business, and this is how
        // Google is told so. Without it they are two entities that happen to
        // share a name, and the reviews on one do nothing for the other.
        sameAs: [SHOP.instagram, SHOP.google, SHOP.tripadvisor].filter(Boolean),
        ...(SHOP.google ? { hasMap: SHOP.google } : {}),
        hasOfferCatalog: {
          "@type": "OfferCatalog",
          name: t.products.tag,
          itemListElement: PRODUCTS.map((p) => ({
            "@type": "Offer",
            itemOffered: { "@id": `${SHOP.domain}/#product-${p.slug}` },
          })),
        },
      },
      {
        "@type": "ItemList",
        "@id": `${url}#catalogue`,
        itemListElement: PRODUCTS.map((p, i) => ({
          "@type": "ListItem", position: i + 1,
          item: {
            "@type": "Product",
            "@id": `${SHOP.domain}/#product-${p.slug}`,
            name: t.products.items[p.slug].name,
            description: t.products.items[p.slug].text,
            ...(p.photo ? { image: `${SHOP.domain}/assets/photos/${p.photo}.webp` } : {}),
            brand: { "@id": `${SHOP.domain}/#business` },
            // The three-different-cenotes way of selling three dives is its own offer.
            offers: p.options.flatMap((o) => [o, ...(o.threeCenotes
              ? [{ ...o, price: o.threeCenotes.price, different: true }] : [])]).map((o) => ({
              "@type": "Offer", price: String(o.price), priceCurrency: "USD",
              ...(p.season ? { availabilityStarts: `--${String(p.season.fromMonth).padStart(2, "0")}-01` } : {}),
              availability: "https://schema.org/InStock",
              url: `${url}#book`,
              priceValidUntil,
              seller: { "@id": `${SHOP.domain}/#business` },
              ...("different" in o ? { name: t.products.threeCenotes }
                : o.dives ? { name: `${o.dives} ${o.dives === 1 ? t.products.dive : t.products.dives}` } : {}),
            })),
          },
        })),
      },
      {
        "@type": "FAQPage",
        "@id": `${url}#faq`,
        mainEntity: t.faq.items.map((q) => ({
          "@type": "Question", name: q.q,
          acceptedAnswer: { "@type": "Answer", text: q.a },
        })),
      },
    ],
  };

  return (
    <>
      <script type="application/ld+json"
              dangerouslySetInnerHTML={{ __html: JSON.stringify(ld) }} />
      <Reveals />
      <Gauge zones={[[10, t.gauge.surface], [26, t.gauge.cavern], [99, t.gauge.deep]]} />
      <Surface locale={locale} nav={nav} reserve={t.nav.reserve} reserveLong={t.nav.reserveLong}
               menuLabel={t.nav.menu} langLabel={t.nav.language} />

      <main id="main">
        {/* ------------------------------------------------------------ hero */}
        <section className="hero">
          <div className="hero__art"><Plate photo="hero" art="cenote-shaft" alt={t.hero.alt} eager /></div>
          <div className="hero__scrim" />
          <div className="caustics" aria-hidden="true" />
          <div className="bubbles" aria-hidden="true">
            {[["12%", 5, 17, 0, 22], ["26%", 3, 23, 3, -16], ["44%", 7, 20, 7, 30],
              ["61%", 4, 26, 1.5, -24], ["73%", 6, 19, 9, 18], ["88%", 3, 24, 5, -12]]
              .map(([left, size, d, dl, x], i) => (
                <i key={i} style={{ left, width: `${size}px`, height: `${size}px`,
                     "--d": `${d}s`, "--dl": `${dl}s`, "--x": `${x}px` } as React.CSSProperties} />
              ))}
          </div>

          <div className="hero__in shell">
            <p className="tag">{t.hero.kicker}</p>
            <h1 className="dsp dsp-xl">
              <span className="l1">{t.hero.l1}</span>
              <span className="l2 ital grad">{t.hero.l2}</span>
            </h1>
            <p className="lede hero__lede">{t.hero.lede}</p>
            <div className="hero__cta">
              <a className="btn btn--lit" href="#book">{t.nav.reserveLong} <Arrow /></a>
              <a className="btn btn--ghost" href="#products">{t.hero.cta2}</a>
            </div>
            <p className="strip data">
              <span>{SHOP.lat.toFixed(2)}°N {Math.abs(SHOP.lon).toFixed(2)}°W</span><i className="dot" />
              <span>{t.hero.water} <b>{SHOP.waterTempC}°C</b></span><i className="dot" />
              <span>{t.hero.viz} <b>{SHOP.visibilityM}</b></span><i className="dot" />
              <span>{t.hero.agencyLabel} <b>{SHOP.agency}</b></span><i className="dot" />
              {/* Two figures, because they are two different things: the
                  cheapest dive and the snorkel tour. One number covering both
                  told whoever read it the wrong one. */}
              <span>{t.hero.fromDive} <b>${FROM_USD}</b></span><i className="dot" />
              <span>{t.hero.fromSnorkel} <b>${SNORKEL_USD}</b></span>
            </p>
          </div>
        </section>

        {/* ----------------------------------------------------------- about */}
        <section className="bay shell" id="about">
          <div className="split">
            <div className="plate" data-rise>
              <Plate photo="guide" art="cavern" alt={t.about.plateAlt} />
              <div className="plate__note data">{t.about.plateNote}</div>
            </div>
            <div data-rise data-rise-d="1">
              <p className="tag">{t.about.tag}</p>
              <h2 className="dsp dsp-lg" style={{ marginTop: "1.1rem" }}>{t.about.h2}</h2>
              <p className="lede" style={{ marginTop: "1.4rem" }}>{t.about.p1}</p>
              <p className="lede" style={{ marginTop: "1rem" }}>{t.about.p2}</p>
              <div style={{ marginTop: "2rem", paddingLeft: "1.2rem", borderLeft: "2px solid var(--turq)" }}>
                <p className="tag tag--plain">{t.about.questionTag}</p>
                <p className="lede" style={{ marginTop: ".7rem" }}>{t.about.question}</p>
              </div>
            </div>
          </div>
        </section>

        {/* -------------------------------------------------------- products */}
        <section className="bay shell" id="products">
          <div className="head2">
            <div data-rise>
              <p className="tag">{t.products.tag}</p>
              <h2 className="dsp dsp-lg" style={{ marginTop: "1.1rem", maxWidth: "16ch" }}
                  dangerouslySetInnerHTML={{ __html: t.products.h2 }} />
            </div>
            <p className="muted" data-rise data-rise-d="1" style={{ maxWidth: "40ch" }}>{t.products.intro}</p>
          </div>

          <div className="dives">
            {PRODUCTS.map((p, i) => {
              const copy = t.products.items[p.slug];
              return (
                <article className="dive" key={p.slug} data-rise data-rise-d={i % 4 || undefined}>
                  <div className="dive__media">
                    <Plate photo={p.photo} art={p.art} alt={copy.alt} />
                    {/* Depth when there is one; "half day" belongs to the snorkel
                        tour alone. A dive whose depth Kay has not given yet shows
                        its season instead of borrowing someone else's label. */}
                    <span className="dive__depth">
                      {p.maxDepthM ? `MAX ${p.maxDepthM} M · ${p.maxDepthFt} FT`
                        : p.kind === "snorkel" ? t.products.halfDay.toUpperCase()
                        : t.products.seasonValue[p.slug]?.toUpperCase() ?? ""}
                    </span>
                  </div>
                  <div className="dive__body">
                    <h3 className="dive__name">{copy.name}</h3>
                    <p className="data" style={{ color: "var(--turq)", marginTop: "-.25rem" }}>{copy.tagline}</p>
                    <p className="dive__txt">{copy.text}</p>

                    {p.sites && (
                      <div className="sites">
                        <p className="sites__t">{t.products.sitesTag}</p>
                        {p.sites.filter((x) => x.deep).map((x) => (
                          <div className="sites__r" key={x.slug}>
                            <span>{t.products.sites[x.slug].name}</span>
                            <b>{t.products.sites[x.slug].depth}</b>
                          </div>
                        ))}
                      </div>
                    )}

                    <dl className="spec">
                      <div><dt>{t.products.needs}</dt><dd>{t.products.level[p.level]}</dd></div>
                      <div><dt>{t.products.where}</dt>
                        <dd>{p.locations.map((l) => t.products.places[l]).join(" · ")}</dd></div>
                      {p.diveTime && <div><dt>{t.products.time}</dt><dd>{p.diveTime}</dd></div>}
                      {p.season && <div><dt>{t.products.seasonTag}</dt>
                        <dd>{t.products.seasonValue[p.slug]}</dd></div>}
                    </dl>

                    <ul className="prices">
                      {p.options.map((o) => (
                        <li key={o.dives}>
                          <span>{o.dives
                            ? `${o.dives} ${o.dives === 1 ? t.products.dive : t.products.dives}`
                            : t.products.halfDay}</span>
                          <b>${o.price}</b>
                        </li>
                      ))}
                      {p.options.filter((o) => o.threeCenotes).map((o) => (
                        <li key={`${o.dives}-different`}>
                          <span>{t.products.threeCenotes}</span>
                          <b>${o.threeCenotes!.price}</b>
                        </li>
                      ))}
                      {p.options.filter((o) => o.groupPrice != null).map((o) => (
                        <li key={`${o.dives}-group`}>
                          <span>{t.products.groupEach}</span>
                          <b>${o.groupPrice}</b>
                        </li>
                      ))}
                      <li className="prices__note"><span>{t.products.perDiver}</span></li>
                      {p.kind === "dive" && <li className="prices__note"><span>{t.products.multiDay}</span></li>}
                    </ul>

                    {/* Only where this locale has the page. The link is the
                        whole point of writing one: the card answers "what is
                        it", the page answers everything after that. */}
                    {hasPage.has(p.slug) && (
                      <p className="dive__more">
                        <a href={pathFor(locale, `/${p.slug}/`)}>{t.exp.more2}</a>
                      </p>
                    )}
                  </div>
                </article>
              );
            })}
          </div>
        </section>

        {/* --------------------------------------------------------- cenotes
            Only once the guide is published: until Kay has checked every
            position, the map lives on the unlisted guide pages alone. */}
        {GUIDE_PUBLISHED && (
            <section className="bay" id="cenotes">
              <div className="shell head2">
                <div data-rise>
                  <p className="tag">{t.cenotes.homeTag}</p>
                  <h2 className="dsp dsp-lg" style={{ marginTop: "1.1rem" }}
                      dangerouslySetInnerHTML={{ __html: t.cenotes.homeH2 }} />
                </div>
                <div data-rise data-rise-d="1" style={{ maxWidth: "40ch" }}>
                  <p className="muted">{t.cenotes.homeIntro}</p>
                  <a className="btn btn--ghost" style={{ marginTop: "1.3rem" }}
                     href={pathFor(locale, "/cenotes/")}>{t.cenotes.homeCta} <Arrow /></a>
                </div>
              </div>
              {/* The shell's width, not .wide: the depth gauge runs down the
                  left edge of the home page and would sit on the map's key. */}
              <div className="shell">
                <CenoteMap t={mapCopy(t.cenotes)} base={pathFor(locale, "/cenotes/")} />
              </div>
            </section>
        )}

        {/* -------------------------------------------------------- included */}
        <section className="bay shell" id="included">
          <div className="head2">
            <div data-rise>
              <p className="tag">{t.included.tag}</p>
              <h2 className="dsp dsp-lg" style={{ marginTop: "1.1rem" }}
                  dangerouslySetInnerHTML={{ __html: t.included.h2 }} />
            </div>
            <p className="muted" data-rise data-rise-d="1" style={{ maxWidth: "38ch" }}>{t.included.intro}</p>
          </div>
          <div className="courses" data-rise>
            {includeKeys.map((k) => (
              <article className="course" key={k}>
                <h3 className="course__n">{t.included.items[k].name}</h3>
                <p className="course__d">{t.included.items[k].text}</p>
              </article>
            ))}
          </div>
        </section>

        {/* ------------------------------------------------------- logistics */}
        <section className="bay shell" id="logistics">
          <div className="head2">
            <div data-rise>
              <p className="tag">{t.logistics.tag}</p>
              <h2 className="dsp dsp-lg" style={{ marginTop: "1.1rem" }}
                  dangerouslySetInnerHTML={{ __html: t.logistics.h2 }} />
            </div>
            <div data-rise data-rise-d="1" style={{ maxWidth: "38ch" }}>
              <p className="tag tag--plain">{t.logistics.meetTag}</p>
              <p className="muted" style={{ marginTop: ".6rem" }}>{t.logistics.meetText}</p>
              {/* The street, which the page never gave: "Easy Chango Dive
                  Center" is a name you can only act on if you already know
                  the town. Marked up as an address so a phone offers it to
                  the maps app, and linked straight to directions — at seven
                  in the morning nobody wants to retype a street name. */}
              <address className="meet__at">
                {SHOP.meetingPoint}<br />{SHOP.meetingAddress}
              </address>
              <a className="meet__go" href={SHOP.meetingMap} target="_blank" rel="noopener">
                {t.logistics.meetDirections}
                <svg width="14" height="8" viewBox="0 0 14 8" fill="none" aria-hidden="true">
                  <path d="M1 4h11M9 1l3 3-3 3" stroke="currentColor" strokeWidth="1.4"
                        strokeLinecap="round" strokeLinejoin="round" />
                </svg>
              </a>
            </div>
          </div>

          <div className="split" style={{ alignItems: "start" }}>
            <div data-rise>
              <p className="tag tag--plain">{t.logistics.pickupTag}</p>
              <ul className="pick" style={{ marginTop: "1.1rem" }}>
                {PICKUPS.map((p) => (
                  <li key={p.slug}>
                    <div>
                      <b>{t.logistics.pickups[p.slug].name}</b>
                      <span>{t.logistics.pickups[p.slug].text}</span>
                    </div>
                    <em>{t.logistics.pickups[p.slug].price}</em>
                  </li>
                ))}
              </ul>
            </div>

            <div data-rise data-rise-d="1">
              <p className="tag tag--plain">{t.logistics.timesTag}</p>
              <div className="slots" style={{ marginTop: "1.1rem" }}>
                {SCHEDULES.filter((s) => s.start).map((s) => (
                  <span className="slot" key={s.slug}>{s.start}–{s.end}</span>
                ))}
              </div>
              <p className="muted" style={{ marginTop: "1.1rem" }}>{t.logistics.timesText}</p>
              <div style={{ marginTop: "1.8rem", paddingLeft: "1.2rem", borderLeft: "2px solid var(--turq)" }}>
                <p className="tag tag--plain">{t.logistics.limitsTag}</p>
                <p className="muted" style={{ marginTop: ".6rem" }}>{t.logistics.limits}</p>
              </div>
            </div>
          </div>
        </section>

        {/* --------------------------------------------------------- gallery */}
        {GALLERY.length > 0 && (
        <section className="bay shell" id="gallery">
          <div className="head2">
            <div data-rise>
              <p className="tag">{t.gallery.tag}</p>
              <h2 className="dsp dsp-lg" style={{ marginTop: "1.1rem" }}
                  dangerouslySetInnerHTML={{ __html: t.gallery.h2 }} />
            </div>
          </div>
          <div className="gal" data-count={GALLERY.length} data-rise>
            {GALLERY.map((g) => {
              const key = g.video ?? g.photo!;
              return (
                <figure className="gal__t" key={key}>
                  {g.video
                    ? <GalleryVideo src={`/assets/video/${g.video}.mp4`} poster={`/assets/video/${g.video}.webp`}
                                    label={t.gallery.captions[key]} play={t.gallery.play} pause={t.gallery.pause}
                                    width={g.width} height={g.height} />
                    : <Plate photo={g.photo!} art="cenote-shaft" alt={t.gallery.captions[key]} />}
                  <figcaption>{t.gallery.captions[key]}</figcaption>
                </figure>
              );
            })}
          </div>
        </section>
        )}

        {/* --------------------------------------------------------- reviews */}
        {/* After the gallery and before Kay's own line: five people who have
            already dived say it, then he answers for safety, then the form.
            Not marked up as structured data — see content/reviews.ts. */}
        <section className="bay shell" id="reviews">
          <div className="head2">
            <div data-rise>
              <p className="tag">{t.reviews.tag}</p>
              <h2 className="dsp dsp-lg" style={{ marginTop: "1.1rem", maxWidth: "20ch" }}>{t.reviews.h2}</h2>
            </div>
            <div data-rise data-rise-d="1" style={{ maxWidth: "38ch" }}>
              <ReviewScore t={t.reviews} />
              <p className="muted">{t.reviews.intro}</p>
              {SHOP.google ? (
                <p style={{ marginTop: ".9rem" }}>
                  <a className="lnk" href={SHOP.google} target="_blank" rel="noopener nofollow">{t.reviews.all}</a>
                </p>
              ) : null}
            </div>
          </div>
          <Reviews t={t.reviews} />
        </section>

        {/* ----------------------------------------------------------- quote */}
        <section className="bay shell">
          <blockquote className="quote" data-rise>
            “{t.quote.text}”<cite>{t.quote.cite}</cite>
          </blockquote>
        </section>

        {/* ------------------------------------------------------------ book */}
        <section className="bay shell" id="book">
          <div className="head2">
            <div data-rise>
              <p className="tag">{t.book.tag}</p>
              <h2 className="dsp dsp-lg" style={{ marginTop: "1.1rem" }}
                  dangerouslySetInnerHTML={{ __html: t.book.h2 }} />
            </div>
            <p className="muted" data-rise data-rise-d="1" style={{ maxWidth: "38ch" }}>{t.book.intro}</p>
          </div>
          <div data-rise>
            <Booking t={t.book} products={t.products} logistics={t.logistics} locale={locale} />
          </div>
        </section>

        {/* ----------------------------------------------------- visit, ruins */}
        {/* Between Gallery and Questions as asked, but after the booking form:
            eighteen reference cards ahead of it would put a long scroll between
            a diver who has decided and the button. Neither section sells
            anything — they are here to be useful and to be found. */}
        <section className="bay shell" id="visit">
          <div className="head2">
            <div data-rise>
              <p className="tag">{t.visit.tag}</p>
              <h2 className="dsp dsp-lg" style={{ marginTop: "1.1rem", maxWidth: "16ch" }}
                  dangerouslySetInnerHTML={{ __html: t.visit.h2 }} />
            </div>
            <p className="muted" data-rise data-rise-d="1" style={{ maxWidth: "40ch" }}>
              {t.visit.intro}
            </p>
          </div>
          <Visit t={t.visit} locale={locale} />
          <p className="places__note" data-rise>{t.visit.note}</p>
        </section>

        <section className="bay shell" id="ruins">
          <div className="head2">
            <div data-rise>
              <p className="tag">{t.ruins.tag}</p>
              <h2 className="dsp dsp-lg" style={{ marginTop: "1.1rem", maxWidth: "16ch" }}
                  dangerouslySetInnerHTML={{ __html: t.ruins.h2 }} />
            </div>
            <p className="muted" data-rise data-rise-d="1" style={{ maxWidth: "40ch" }}>
              {t.ruins.intro}
            </p>
          </div>
          <Ruins t={t.ruins} />
        </section>

        {/* ------------------------------------------------------------- faq */}
        <section className="bay shell" id="faq">
          <div className="head2">
            <div data-rise>
              <p className="tag">{t.faq.tag}</p>
              <h2 className="dsp dsp-lg" style={{ marginTop: "1.1rem" }}
                  dangerouslySetInnerHTML={{ __html: t.faq.h2 }} />
            </div>
          </div>
          <div className="faq" data-rise>
            {t.faq.items.map((q, i) => (
              <details key={q.q} open={i === 0}>
                <summary>{q.q}</summary>
                <p>{q.a}</p>
              </details>
            ))}
          </div>
        </section>

        {/* ------------------------------------------------------------- cta */}
        <section className="bay wide">
          <div className="band" data-rise>
            <div className="band__art"><Plate photo="band" art="the-pit" alt={t.cta.bandAlt} /></div>
            <p className="tag tag--plain" style={{ justifyContent: "center" }}>{t.cta.kicker}</p>
            <h2 className="dsp dsp-lg" style={{ marginTop: "1rem" }}>{t.cta.h2}</h2>
            <p className="lede" style={{ margin: "1.2rem auto 0" }}>{t.cta.lede}</p>
            <div className="hero__cta" style={{ justifyContent: "center", marginTop: "2rem" }}>
              <a className="btn btn--lit" href="#book">{t.nav.reserveLong} <Arrow /></a>
              <a className="btn btn--ghost" href={SHOP.instagram} rel="noopener">{t.cta.instagram}</a>
            </div>
          </div>
        </section>
      </main>

      <Footer t={t} locale={locale} />
    </>
  );
}
