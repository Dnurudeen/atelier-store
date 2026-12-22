/**
 * Seller fulfilment helpers (Jumia Vendor Center style):
 * Pending → Ready to ship (package + label) → Shipped (reference submitted) → Delivered (scan / buyer confirm).
 */

export const VENDOR_ORDER_TABS = [
  { value: "pending", label: "Pending" },
  { value: "ready_to_ship", label: "Ready to ship" },
  { value: "shipped", label: "Shipped" },
  { value: "delivered", label: "Delivered" },
  { value: "delivery_failed", label: "Delivery failed" },
  { value: "cancelled", label: "Cancelled" },
  { value: "returned", label: "Returned" },
  { value: "all", label: "All" },
] as const;

export type VendorOrderTab = (typeof VENDOR_ORDER_TABS)[number]["value"];

const TAB_ALIASES: Record<string, VendorOrderTab> = { new: "pending", processing: "pending", closed: "cancelled", paid: "pending" };

/** Map a ?status= value (including older bookmarked names) to a current tab. */
export function normalizeVendorTab(value: string | null | undefined): VendorOrderTab {
  if (!value) return "pending";
  if (TAB_ALIASES[value]) return TAB_ALIASES[value];
  return VENDOR_ORDER_TABS.some((t) => t.value === value) ? (value as VendorOrderTab) : "pending";
}

/** The next fulfilment step a seller should take for a shipment, or null when nothing is due. */
export function nextSellerStep(status: string): "package" | "ship" | "reship" | null {
  if (status === "paid" || status === "processing") return "package";
  if (status === "ready_to_ship") return "ship";
  if (status === "delivery_failed") return "reship";
  return null;
}

/** Statuses in which the seller may print the label (buyer contact is on it). */
export function canPrintLabel(status: string): boolean {
  return ["ready_to_ship", "shipped", "delivery_failed", "delivered", "completed", "returned"].includes(status);
}

const num = (v: number | string | null | undefined) => (v === null || v === undefined || v === "" ? null : Number(v));

/** A product's shipping estimate, falling back to its store's flat fee. */
export function productShippingFee(product: { shipping_fee?: number | string | null; store?: { shipping_fee?: number | string | null } | null }): number {
  return num(product.shipping_fee) ?? num(product.store?.shipping_fee) ?? 0;
}

/** One package per seller: it costs the highest shipping estimate among its items. */
export function packageShippingFee(products: Parameters<typeof productShippingFee>[0][]): number {
  return products.reduce((max, p) => Math.max(max, productShippingFee(p)), 0);
}

export function paymentTypeLabel(method?: string | null): string {
  return method === "pay_on_delivery" ? "Pay on delivery" : "Prepaid";
}

/** "Pending since 2 days" style age, in whole hours/days. */
export function pendingSince(iso: string, now: number = Date.now()): string {
  const ms = Math.max(0, now - new Date(iso).getTime());
  const hours = Math.floor(ms / 3_600_000);
  if (hours < 1) return "less than an hour";
  if (hours < 24) return `${hours} hour${hours === 1 ? "" : "s"}`;
  const days = Math.floor(hours / 24);
  return `${days} day${days === 1 ? "" : "s"}`;
}

export const CONFIRMED_BY_LABEL: Record<string, string> = {
  buyer: "Confirmed by the customer",
  admin: "Confirmed by Atelier",
  auto: "Confirmed automatically",
};

export const COURIER_SUGGESTIONS = ["GIG Logistics", "DHL", "Kwik Delivery", "Sendbox", "GIGL Express", "Red Star Express", "Own rider"];
/** Pull the scan token out of a label QR URL (…/scan/<token>) or accept a bare token. */
export function tokenFromScan(raw: string): string | null {
  const value = raw.trim();
  const match = value.match(/\/scan\/([A-Za-z0-9]{20,64})(?:[/?#]|$)/);
  if (match) return match[1];
  return /^[A-Za-z0-9]{20,64}$/.test(value) ? value : null;
}


/** A package code as printed under the label barcode, e.g. AT-LAG-12-AB12CD. */
export function packageCodeFromScan(raw: string): string | null {
  const value = raw.replace(/\s+/g, "").toUpperCase();
  return /^AT-[A-Z]{2,3}-\d+-[A-Z0-9]{4,12}$/.test(value) ? value : null;
}

/** What a scanned value is: the customer QR (token / scan URL) or the seller barcode (package code). */
export function classifyScan(raw: string): { kind: "qr"; token: string } | { kind: "barcode"; code: string } | null {
  const code = packageCodeFromScan(raw);
  if (code) return { kind: "barcode", code };
  const token = tokenFromScan(raw);
  return token ? { kind: "qr", token } : null;
}
