import type { SellerVerification, Store, VerificationCheck, VerificationReport } from "@/lib/api";

export const ID_TYPES: { value: SellerVerification["id_document_type"]; label: string }[] = [
  { value: "nin_slip", label: "NIN slip" },
  { value: "drivers_licence", label: "Driver's licence" },
  { value: "passport", label: "International passport" },
  { value: "voters_card", label: "Voter's card" },
];

export const isElevenDigits = (value: string) => /^\d{11}$/.test(value.trim());

/** Normalise a CAC number the way the API stores it: "rc 123-4567" → "RC1234567". */
export function normaliseCac(value: string): string {
  return value.replace(/[\s-]/g, "").toUpperCase();
}

export const isCacNumber = (value: string) => /^(RC|BN|IT)?\d{4,9}$/.test(normaliseCac(value));

/** What the Seller Center banner should say about the store's review. */
export function reviewBanner(store: Pick<Store, "status" | "status_reason">, verification: SellerVerification | null | undefined) {
  if (store.status === "approved") {
    return verification ? null : { tone: "info" as const, title: "Add your verification documents", text: "Keep your store verified: add your NIN or BVN and a photo of your ID in Store settings.", cta: true };
  }
  if (store.status === "suspended") return { tone: "error" as const, title: "Your store is suspended", text: store.status_reason ?? "Contact support to restore selling.", cta: false };
  if (!verification) {
    return { tone: "warn" as const, title: "Submit your verification documents", text: "Your store goes live after we verify your identity. Add your NIN or BVN and a photo of a government ID (CAC is optional).", cta: true };
  }
  if (verification.status === "rejected" || store.status === "rejected") {
    return { tone: "error" as const, title: "Your documents need attention", text: verification.rejection_reason ?? store.status_reason ?? "Update your documents and submit them again.", cta: true };
  }
  return { tone: "warn" as const, title: "We're reviewing your documents", text: "This usually takes up to 2 business days. You can prepare product drafts meanwhile; they go live once your store is approved.", cta: false };
}

export const CHECK_ORDER: VerificationCheck["key"][] = ["id_document", "bank", "duplicates", "identity", "formats", "cac"];

export const VERDICT_COPY: Record<VerificationReport["verdict"], { label: string; tone: string }> = {
  looks_good: { label: "Looks good", tone: "bg-emerald-50 text-emerald-900 ring-emerald-200" },
  review: { label: "Review the warnings", tone: "bg-amber-50 text-amber-900 ring-amber-200" },
  needs_attention: { label: "Needs a closer look", tone: "bg-rose-50 text-rose-900 ring-rose-200" },
};

/**
 * Read the text on an ID photo with Tesseract.js. It runs in this browser (WebAssembly),
 * so the document image is never sent to a third party.
 */
export async function readIdText(imageUrl: string, onProgress?: (pct: number) => void): Promise<string> {
  const { createWorker } = await import("tesseract.js");
  const worker = await createWorker("eng", 1, {
    logger: (m: { status: string; progress: number }) => {
      if (m.status === "recognizing text") onProgress?.(Math.round(m.progress * 100));
    },
  });
  try {
    const { data } = await worker.recognize(imageUrl);
    return data.text ?? "";
  } finally {
    await worker.terminate();
  }
}
