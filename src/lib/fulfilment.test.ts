import { describe, expect, it } from "vitest";
import { canPrintLabel, nextSellerStep, normalizeVendorTab, packageShippingFee, paymentTypeLabel, pendingSince, productShippingFee, tokenFromScan, classifyScan, packageCodeFromScan } from "./fulfilment";

describe("normalizeVendorTab", () => {
  it("keeps current tabs and maps legacy names", () => {
    expect(normalizeVendorTab("ready_to_ship")).toBe("ready_to_ship");
    expect(normalizeVendorTab("new")).toBe("pending");
    expect(normalizeVendorTab("processing")).toBe("pending");
    expect(normalizeVendorTab("closed")).toBe("cancelled");
    expect(normalizeVendorTab("bogus")).toBe("pending");
    expect(normalizeVendorTab(null)).toBe("pending");
  });
});

describe("seller steps", () => {
  it("walks the package → ship pipeline", () => {
    expect(nextSellerStep("paid")).toBe("package");
    expect(nextSellerStep("processing")).toBe("package");
    expect(nextSellerStep("ready_to_ship")).toBe("ship");
    expect(nextSellerStep("delivery_failed")).toBe("reship");
    expect(nextSellerStep("shipped")).toBeNull();
    expect(nextSellerStep("delivered")).toBeNull();
  });

  it("only allows the label once the package exists", () => {
    expect(canPrintLabel("paid")).toBe(false);
    expect(canPrintLabel("ready_to_ship")).toBe(true);
    expect(canPrintLabel("delivered")).toBe(true);
    expect(canPrintLabel("cancelled")).toBe(false);
  });
});

describe("shipping fees", () => {
  const store = { shipping_fee: "2000.00" };
  it("uses the product estimate, falling back to the store fee", () => {
    expect(productShippingFee({ shipping_fee: "1500.00", store })).toBe(1500);
    expect(productShippingFee({ shipping_fee: null, store })).toBe(2000);
    expect(productShippingFee({ shipping_fee: 0, store })).toBe(0);
    expect(productShippingFee({})).toBe(0);
  });

  it("charges the highest estimate per package", () => {
    expect(packageShippingFee([{ shipping_fee: 1500, store }, { shipping_fee: 6000, store }, { store }])).toBe(6000);
    expect(packageShippingFee([])).toBe(0);
  });
});

describe("labels", () => {
  it("formats payment type and age", () => {
    expect(paymentTypeLabel("pay_on_delivery")).toBe("Pay on delivery");
    expect(paymentTypeLabel("prepaid")).toBe("Prepaid");
    const now = Date.parse("2026-12-10T12:00:00Z");
    expect(pendingSince("2026-12-10T11:30:00Z", now)).toBe("less than an hour");
    expect(pendingSince("2026-12-10T07:00:00Z", now)).toBe("5 hours");
    expect(pendingSince("2026-12-08T11:00:00Z", now)).toBe("2 days");
  });
});

describe("tokenFromScan", () => {
  const token = "a".repeat(40);
  it("reads a label URL or a bare token", () => {
    expect(tokenFromScan(`https://atelier.ng/scan/${token}`)).toBe(token);
    expect(tokenFromScan(`  ${token} `)).toBe(token);
    expect(tokenFromScan(`https://atelier.ng/scan/${token}?x=1`)).toBe(token);
  });
  it("rejects anything else", () => {
    expect(tokenFromScan("https://evil.example/login")).toBeNull();
    expect(tokenFromScan("short")).toBeNull();
    expect(tokenFromScan("../../etc/passwd")).toBeNull();
  });
});

describe("barcode vs QR", () => {
  it("recognises package codes from a barcode scanner", () => {
    expect(packageCodeFromScan(" at-lag-12-ab12cd ")).toBe("AT-LAG-12-AB12CD");
    expect(packageCodeFromScan("AT-NG-4-TTCESE")).toBe("AT-NG-4-TTCESE");
    expect(packageCodeFromScan("hello")).toBeNull();
  });
  it("routes QR to the customer page and barcodes to the seller ship flow", () => {
    const token = "b".repeat(40);
    expect(classifyScan(`https://atelier.ng/scan/${token}`)).toEqual({ kind: "qr", token });
    expect(classifyScan("AT-LAG-12-AB12CD")).toEqual({ kind: "barcode", code: "AT-LAG-12-AB12CD" });
    expect(classifyScan("nonsense")).toBeNull();
  });
});
