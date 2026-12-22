import { describe, expect, it } from "vitest";
import type { SellerVerification } from "./api";
import { isCacNumber, isElevenDigits, normaliseCac, reviewBanner } from "./verification";

const v = (status: SellerVerification["status"], reason: string | null = null) => ({ status, rejection_reason: reason }) as SellerVerification;

describe("verification helpers", () => {
  it("validates numbers", () => {
    expect(isElevenDigits("12345678901")).toBe(true);
    expect(isElevenDigits("1234567890")).toBe(false);
    expect(isElevenDigits("1234567890a")).toBe(false);
    expect(normaliseCac("rc 123-4567")).toBe("RC1234567");
    expect(isCacNumber("BN 1234567")).toBe(true);
    expect(isCacNumber("hello")).toBe(false);
  });

  it("tells a pending seller what to do next", () => {
    expect(reviewBanner({ status: "pending" }, null)?.title).toBe("Submit your verification documents");
    expect(reviewBanner({ status: "pending" }, v("submitted"))?.title).toBe("We're reviewing your documents");
    expect(reviewBanner({ status: "rejected", status_reason: "Blurry ID" }, v("rejected", "Blurry ID"))?.text).toBe("Blurry ID");
    expect(reviewBanner({ status: "approved" }, v("approved"))).toBeNull();
    expect(reviewBanner({ status: "approved" }, null)?.cta).toBe(true);
    expect(reviewBanner({ status: "suspended", status_reason: "Fraud check" }, v("approved"))?.text).toBe("Fraud check");
  });
});
