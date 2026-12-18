import { PUBLISHED_LOCALES } from "@/content/products";

/** Every locale the site has copy slots for. */
export const LOCALES = ["en", "es", "fr"] as const;
export type Locale = (typeof LOCALES)[number];
export const DEFAULT_LOCALE: Locale = "en";

/**
 * The locales that are actually built and indexed — the translated ones.
 * Everything that faces a search engine (routes, sitemap, hreflang, the
 * language switcher) reads this, never LOCALES, so an untranslated locale
 * cannot leak out as a duplicate of the English page.
 */
export const LIVE_LOCALES = LOCALES.filter((l) =>
  PUBLISHED_LOCALES.includes(l),
) as readonly Locale[];

export function isLocale(v: string): v is Locale {
  return (LOCALES as readonly string[]).includes(v);
}

/**
 * Open Graph wants a full language_TERRITORY tag, not a bare code — a plain
 * "es" is ignored by the crawlers. Mexico for Spanish, since that is where
 * the shop is and who else reads the page.
 */
export const OG_LOCALE: Record<Locale, string> = {
  en: "en_US",
  es: "es_MX",
  fr: "fr_FR",
};

/**
 * Every locale gets its own prefix. Static export writes en/index.html,
 * es/index.html and fr/index.html; .htaccess sends the bare root to the
 * default one. Trailing slashes throughout, to match trailingSlash: true.
 */
export function pathFor(locale: Locale, path = "/") {
  return path === "/" ? `/${locale}/` : `/${locale}${path}`;
}

/* ---------------------------------------------------------------- shapes --
   Declared rather than inferred from en.json, so a key missing from a
   translation is a compile error instead of "undefined" on a live page.     */

export interface ProductCopy { name: string; tagline: string; text: string; alt: string }
export interface IncludeCopy { name: string; text: string }
export interface Qa { q: string; a: string }
/** A cenote a visitor can drive to on their own — not a dive site, which is CenoteCopy. */
export interface VisitCopy { name: string; blurb: string; good: string; tip: string }
/** A Maya site within reach of Tulum. */
export interface RuinCopy { name: string; blurb: string; see: string; combine: string }
/** `note` is the second paragraph only the thanks page has: what to bring on the day. */
export interface Outcome { tag: string; h2: string; p: string; note?: string; cta: string }

/**
 * The guide's strings. `items` is Kay's own text for each cenote, keyed by the
 * slugs in content/cenotes.json; `compass` is N, NE, E… NW in that order.
 */
export type CenoteCopy = Record<
  "metaTitle" | "metaDescription" | "tag" | "h1" | "intro" | "preview" | "approx"
  | "mapLabel" | "mapLoading" | "mapError" | "zoomIn" | "zoomOut" | "reset"
  | "gestureWin" | "gestureMac" | "gestureTouch" | "cluster" | "close"
  | "filter" | "all" | "count" | "none" | "diveDepth" | "cenoteDepth" | "upTo"
  | "levelTag" | "fromTulum" | "snorkelToo" | "see" | "divesTag" | "nearbyTag"
  | "back" | "illustration" | "artAlt" | "homeTag" | "homeH2" | "homeIntro" | "homeCta"
  | "lightTag" | "ownTag" | "faqTag"
  | "planTag" | "planNote" | "planCredit" | "planCreditCentre" | "planOpen", string
> & {
  compass: string[];
  types: Record<"open" | "cavern" | "deep", string>;
  filters: Record<"open" | "cavern" | "deep" | "snorkel", string>;
  levels: Record<"none" | "open-water" | "advanced", string>;
  items: Record<string, string>;
  /** Alt text for each cenote's own photograph, keyed by slug. */
  alts: Record<string, string>;
  /**
   * What each illustration shows, keyed by the art file's name — not by slug,
   * because the drawings are typological: one cavern scene serves Dos Ojos,
   * Tak Be Luum and Nohoch Nah Chich. Captioning one of those "a plan of this
   * cenote" would be a lie, so the text describes the kind of dive and
   * artNote says so outright.
   */
  arts: Record<string, string>;
  artNote: string;
  /** What each cenote's dive map shows, for its alt text, keyed by slug. */
  planAlts: Record<string, string>;
  /**
   * Kay's own write-up of a cenote, keyed by slug: how the dive goes, when to
   * come, what it is like if you turn up on your own, and its questions.
   *
   * Only the cenotes he has described are in here. A cenote with no entry
   * keeps the short page it has today, which is honest — the alternative is
   * padding ten pages to a word count, and a cenote page padded with guesses
   * is a safety problem before it is an SEO one.
   */
  deep: Record<string, {
    /**
     * The dive itself, in the order it happens, cut into sections that carry
     * their own heading. Free-form on purpose: what is worth a heading differs
     * per cenote — Angelita's cloud, El Pit's halocline — and a fixed shape
     * would force every write-up through the same four boxes.
     */
    sections: Array<{ h: string; p: string[] }>;
    light?: string;
    own?: string;
    faq: Qa[];
  }>;
  /**
   * The words around a cenote's own photographs and video, keyed by slug:
   * a heading, a line under it, the video's caption, and one alt text per
   * photograph, in the order content/cenotes.json lists them.
   */
  media?: Record<string, { h: string; intro: string; video: string; alts: string[] }>;
};

/**
 * The guide's strings without Kay's write-ups. The index is a client
 * component, so whatever it is handed is serialised into the page: passing
 * the whole dictionary shipped fifteen thousand words of prose that the index
 * never renders. The cards need `items`; nothing on that page needs `deep`.
 */
export type CardCopy = Omit<CenoteCopy, "deep" | "media">;
export function cardCopy(c: CenoteCopy): CardCopy {
  const { deep, media, ...rest } = c;
  void deep; void media;
  return rest;
}

/** Less again: all the map itself needs, with no per-cenote prose at all. */
export type MapCopy = Omit<CardCopy, "items" | "alts" | "arts">;
export function mapCopy(c: CardCopy): MapCopy {
  const { items, alts, arts, ...rest } = c;
  void items; void alts; void arts;
  return rest;
}

export interface Dictionary {
  meta: { title: string; description: string };
  nav: Record<"about" | "products" | "included" | "logistics" | "gallery" | "faq"
            | "cenotes" | "visit" | "ruins" | "reserve" | "reserveLong" | "menu" | "language", string>;
  hero: Record<"kicker" | "l1" | "l2" | "lede" | "cta2" | "alt"
             | "water" | "viz" | "fromDive" | "fromSnorkel" | "agency" | "agencyLabel", string>;
  gauge: Record<"surface" | "cavern" | "deep", string>;
  about: Record<"tag" | "h2" | "p1" | "p2" | "questionTag" | "question"
              | "plateAlt" | "plateNote", string>;
  products: {
    tag: string; h2: string; intro: string;
    from: string; dive: string; dives: string; perDiver: string;
    /** price row for 2+ divers, e.g. "2 or more, each" */ groupEach: string;
    /** the three-dive option with every dive in a different cenote */ threeCenotes: string;
    /** the multi-day discount, under a dive's prices */ multiDay: string;
    depth: string; time: string; where: string; needs: string; halfDay: string;
    sitesTag: string;
    /** Months a seasonal product runs, keyed by product slug. */
    seasonValue: Record<string, string>;
    seasonTag: string;
    level: Record<string, string>;
    places: Record<string, string>;
    items: Record<string, ProductCopy>;
    sites: Record<string, { name: string; depth: string; note: string }>;
  };
  logistics: {
    tag: string; h2: string;
    meetTag: string; meetText: string; meetDirections: string;
    pickupTag: string;
    pickups: Record<string, { name: string; text: string; price: string }>;
    timesTag: string; timesText: string;
    limitsTag: string; limits: string;
  };
  included: {
    tag: string; h2: string; intro: string;
    items: Record<string, IncludeCopy>;
  };
  gallery: { tag: string; h2: string; play: string; pause: string; captions: Record<string, string> };
  /* The two reference sections on the home page. "visit" is cenotes a visitor
     can reach on their own — deliberately not `cenotes`, which the dive guide
     owns. Their label maps are keyed by the values in content/places.json, so
     adding a crowd level or a cenote type there and forgetting the word for it
     here is a compile error rather than a blank cell. */
  visit: {
    tag: string; h2: string; intro: string;
    typeLabel: Record<string, string>;
    activityLabel: Record<string, string>;
    weDive: string; weDiveCta: string;
    goodLabel: string; tipLabel: string;
    note: string;
    items: Record<string, VisitCopy>;
  };
  ruins: {
    tag: string; h2: string; intro: string;
    fromLabel: string; stayLabel: string; entryLabel: string; hoursLabel: string;
    lastEntryLabel: string; seeLabel: string; combineLabel: string;
    crowdLabel: Record<string, string>;
    walkLabel: Record<string, string>;
    transitLabel: Record<string, string>;
    nationalLabel: string; foreignLabel: string; culturLabel: string;
    parkingLabel: string; extraPossible: string; bookingRequired: string;
    priceNote: string; ferryNote: string;
    items: Record<string, RuinCopy>;
  };
  /** The reviews block. The reviews themselves live in content/reviews.json
      and are never translated — only this chrome around them is. */
  reviews: Record<"tag" | "h2" | "intro" | "stars" | "score" | "onGoogle" | "all", string>;
  /** The page each experience gets of its own. `items` is keyed by product
      slug and is EMPTY in a locale whose copy is not written yet -- that
      locale simply builds no experience pages. */
  exp: {
    crumb: string; bookTag: string; bookH2: string;
    whoTag: string; dayTag: string; includedTag: string;
    sitesTag: string; faqTag: string; moreTag: string; more: string; more2: string;
    items: Record<string, {
      title: string; description: string;
      h1: string; lede: string; who: string;
      day: string[]; sites: string; faq: Qa[];
    }>;
  };
  quote: { text: string; cite: string };
  book: Record<string, string> & { certs: string[] };
  faq: { tag: string; h2: string; items: Qa[] };
  cta: Record<"kicker" | "h2" | "lede" | "instagram" | "bandAlt", string>;
  footer: Record<"blurb" | "explore" | "learn" | "find" | "whatsapp" | "email"
                | "place" | "phone" | "meet" | "hoursTag" | "hours", string>;
  booking: Record<"thanks" | "pending" | "failed", Outcome>;
  /** The equipment-sizes questionnaire behind the link in the confirmation email. */
  gear: Record<string, string>;
  /** The cenote guide, its map, and the map section on the home page. */
  cenotes: CenoteCopy;
  /* Sent by php/lib/notify.php once a deposit clears. The strings live with
     the rest of the copy so a translation stays one file, not two. */
  emails: {
    common: Record<"dive" | "dives" | "halfDay" | "divers" | "diver"
                 | "slotOther" | "noCert", string>;
    diver: Record<string, string>;
    shop: Record<string, string>;
  };
}

const dictionaries: Record<Locale, () => Promise<Dictionary>> = {
  en: () => import("../messages/en.json").then((m) => m.default as unknown as Dictionary),
  es: () => import("../messages/es.json").then((m) => m.default as unknown as Dictionary),
  fr: () => import("../messages/fr.json").then((m) => m.default as unknown as Dictionary),
};

export async function getDictionary(locale: Locale): Promise<Dictionary> {
  return dictionaries[locale]();
}
