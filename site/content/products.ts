/* ============================================================================
   Types and derived values over content/products.json.

   The JSON is the single source of truth: this file reads it, and so do the
   PHP endpoints in php/. A price therefore cannot disagree between the page
   that shows it and the server that charges it.
   ========================================================================== */
import data from "./products.json";

export type Level = "none" | "open-water" | "open-water-plus";
export type Kind = "dive" | "course" | "snorkel";

export interface Option {
  dives: number;
  /** USD, what the page shows */
  price: number;
  /** MXN, what Mercado Pago charges: the dollar price at Kay's rate of 18 */
  priceMxn: number;
  /**
   * Per-person price, USD, once a booking has two divers or more. Set only
   * where Kay sells cheaper to a group (the bull sharks: $250 alone, $220
   * each from two). Read through unitPrice(), never directly.
   */
  groupPrice?: number;
  /** MXN beside groupPrice */
  groupPriceMxn?: number;
  /**
   * Sold a second way: each dive in a different cenote, at this price per
   * person, instead of Kay's usual Dos Ojos ×2 plus one. Which of the two a
   * booking is follows from its cenotes (see threeDifferent()), so nothing
   * else has to be stored, and php/lib/pricing.php reads it the same way.
   */
  threeCenotes?: { price: number; priceMxn: number };
}

/**
 * Two days of diving or more in one booking: every dive day costs less per
 * person (USD and MXN). Dives only — a course or the snorkel tour neither
 * counts as a day nor gets the discount. php/lib/pricing.php reads the same.
 */
export const MULTI_DAY = data.multiDayDiscount as { minDiveDays: number; usd: number; mxn: number };

/** Whether these products, one per day, make a multi-day booking. */
export function isMultiDay(days: Product[]): boolean {
  return days.filter((p) => p.kind === "dive").length >= MULTI_DAY.minDiveDays;
}

/** One person's price for one day, with the multi-day discount where it applies. */
export function dayPrice(product: Product, o: Option, divers: number, different: boolean, multiDay: boolean) {
  const u = unitPrice(o, divers, different);
  return multiDay && product.kind === "dive"
    ? { usd: u.usd - MULTI_DAY.usd, mxn: u.mxn - MULTI_DAY.mxn }
    : u;
}

/** Three cenotes, none of them twice: the "three different cenotes" option. */
export function threeDifferent(sites: string[]): boolean {
  return sites.length === 3 && sites.every((s) => s !== "") && new Set(sites).size === 3;
}

/** From this many divers, an option's groupPrice applies to every one. */
export const GROUP_MIN_DIVERS = 2;

/**
 * What one diver pays for this option in a booking of `divers` people.
 * php/lib/pricing.php applies the same rule, so the slate and the charge agree.
 */
export function unitPrice(o: Option, divers: number, different = false): { usd: number; mxn: number } {
  if (different && o.threeCenotes) return { usd: o.threeCenotes.price, mxn: o.threeCenotes.priceMxn };
  return divers >= GROUP_MIN_DIVERS && o.groupPrice != null && o.groupPriceMxn != null
    ? { usd: o.groupPrice, mxn: o.groupPriceMxn }
    : { usd: o.price, mxn: o.priceMxn };
}

/** Months a product is sold in. Wraps the year end when fromMonth > toMonth. */
export interface Season { fromMonth: number; toMonth: number }

/** A cenote you can pick inside Cenote Diving. */
export interface Site {
  slug: string;
  minM: number | null;
  maxM: number | null;
  /** past 30 m, so it needs Advanced or a Deep speciality */
  deep: boolean;
}

export interface Product {
  slug: string;
  kind: Kind;
  level: Level;
  maxDepthFt: number | null;
  maxDepthM: number | null;
  diveTime: string | null;
  locations: string[];
  options: Option[];
  photo: string | null;
  art: string;
  extraIncludes: string[];
  sites?: Site[];
  /**
   * With three dives, the cenote of the first two: the diver chooses only
   * the third. See siteSlots() in content/cenotes.ts.
   */
  threeDiveBase?: string;
  /** Set only on products that are not sold all year. */
  season?: Season;
}

export interface Pickup {
  slug: string;
  /** USD, per booking — it is one van, not one seat */
  price: number;
  /** MXN, Kay's rate of 18 applied to the dollar figure he quoted */
  priceMxn: number;
  /** outside town Kay can only do the drive back */
  returnOnly: boolean;
}

export interface Schedule {
  slug: string;
  start: string | null;
  end: string | null;
}

export const PRODUCTS = data.products as Product[];
export const BOOKABLE = PRODUCTS;
export const ALWAYS_INCLUDED = data.alwaysIncluded as string[];
/**
 * The home page's gallery tiles: a photograph slot, or a video in
 * public/assets/video/ (with a .webp poster of the same name).
 */
export const GALLERY = data.gallery as { photo?: string; video?: string; tall: boolean; width?: number; height?: number }[];
export const PICKUPS = data.pickups as Pickup[];
export const SCHEDULES = data.schedules as Schedule[];
export const SCHEDULE_LIMITS = data.scheduleLimits as {
  twoDiveLatestStart: string;
  casaCenoteSingleLatestStart: string;
};

/** Deepest site Kay names: Cenote Angelita at 35–38 m. */
export const MAX_DEPTH_M = data.maxDepthM;

/**
 * The cheapest dive, for the "from $X" in the meta description and on the
 * Open Graph card. Dives only: the sentence it sits in is about diving, and
 * the snorkel tour is a different thing sold beside it.
 *
 * Read from the catalogue rather than written into the three translations,
 * which is how it came to advertise $80 long after the cheapest dive was
 * $140 — in the one line Google and WhatsApp show the world.
 */
export const FROM_USD = Math.min(
  ...PRODUCTS.filter((p) => p.kind === "dive").flatMap((p) => p.options.map((o) => o.price)),
);

/**
 * Share taken at booking, the balance settled on the day. The slate and
 * php/lib/pricing.php both read it from here, so the figure the diver is
 * shown is the figure Mercado Pago is asked to charge.
 */
export const DEPOSIT_RATE = data.depositRate as number;

/**
 * The day the offer last changed, for <lastmod> in the sitemap. Deliberately
 * not the build date: a redeploy that changes nothing must not tell Google the
 * page is new, or the signal stops meaning anything. Bump it when prices,
 * depths or copy change.
 */
export const CONTENT_UPDATED = data.contentUpdated;

/**
 * Which locales actually go live. A locale whose messages are still the
 * English originals must NOT ship: three URLs carrying the same English text,
 * each claiming a different hreflang, is duplicate content — it costs ranking
 * rather than earning it. Add "es" and "fr" here the day messages/es.json and
 * messages/fr.json are really translated; build-deploy.mjs refuses to build if
 * this list runs ahead of them.
 */
export const PUBLISHED_LOCALES = data.publishedLocales as string[];

/**
 * The experiences that have a page of their own, rather than only a card on
 * the home page. Listed by hand, because a page exists the day its copy is
 * written and not before: twenty-one thin pages saying the same thing in
 * three languages would cost ranking rather than earn it.
 *
 * A locale builds only the ones it actually has copy for -- see the page's
 * generateStaticParams. So Spanish can go live while English is still being
 * translated, and neither ships an empty page.
 */
export const EXPERIENCE_PAGES = data.experiencePages as string[];

/** The snorkel tour's price, beside FROM_USD: Kay quotes two "from" figures
    because they are two different things, and one number for both was always
    going to be wrong for one of them. */
export const SNORKEL_USD = Math.min(
  ...PRODUCTS.filter((p) => p.kind === "snorkel").flatMap((p) => p.options.map((o) => o.price)),
);

export const SHOP = {
  ...data.shop,
  /**
   * Set NEXT_PUBLIC_SITE_URL once the domain is live. `||`, not `??`: an
   * unset GitHub Actions variable expands to an EMPTY STRING, not undefined,
   * and `??` would have happily accepted it — shipping a sitemap, canonicals,
   * hreflang and og:image all pointing at "". Empty falls back too.
   */
  domain: (process.env.NEXT_PUBLIC_SITE_URL || "https://kaydiving.com").replace(/\/$/, ""),
};
