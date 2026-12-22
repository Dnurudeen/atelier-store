"use client";

import Link from "next/link";
import { useRouter } from "next/navigation";
import { FormEvent, useEffect, useRef, useState } from "react";
import { Barcode, Camera, CheckCircle2, MapPin, ScanLine, Truck } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { toast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api";
import { classifyScan, COURIER_SUGGESTIONS, paymentTypeLabel } from "@/lib/fulfilment";
import { formatNaira } from "@/lib/utils";
import { useAuthStore } from "@/store/auth";

type Detector = { detect: (source: HTMLVideoElement) => Promise<{ rawValue: string; format?: string }[]> };
type DetectorCtor = new (options: { formats: string[] }) => Detector;

type PackageSummary = {
  id: number;
  package_code: string;
  status: string;
  order_number: string;
  sold_by: string;
  destination: { city: string | null; state: string | null };
  items: number;
  payment_type: "prepaid" | "pay_on_delivery";
  amount_to_collect: number;
  carrier: string | null;
  tracking_number: string | null;
};

/**
 * One scanner, two jobs:
 *  - BARCODE on the label = seller hand-over: Ready to ship → Shipped (enter the courier reference).
 *  - QR CODE on the label = customer confirms delivery (opens /scan/<token>).
 * Works with the phone camera (BarcodeDetector) or a USB barcode scanner, which types the code and presses Enter.
 */
export default function ScanPage() {
  const router = useRouter();
  const user = useAuthStore((s) => s.user);
  const hydrated = useAuthStore((s) => s.hydrated);
  const videoRef = useRef<HTMLVideoElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);
  const [supported] = useState(() => typeof window !== "undefined" && "BarcodeDetector" in window);
  const [active, setActive] = useState(false);
  const [manual, setManual] = useState("");
  const [message, setMessage] = useState<string | null>(null);
  const [pkg, setPkg] = useState<PackageSummary | null>(null);
  const [shipped, setShipped] = useState(false);
  const [carrier, setCarrier] = useState("");
  const [tracking, setTracking] = useState("");
  const [busy, setBusy] = useState(false);

  const isAdmin = Boolean(user?.roles?.includes("admin"));
  const canShip = isAdmin || Boolean(user?.store);
  const scanPath = isAdmin && !user?.store ? "/admin/scan" : "/vendor/scan";

  async function lookupBarcode(code: string, reference?: { carrier: string; tracking_number: string }) {
    if (!user) {
      router.push(`/login?next=${encodeURIComponent("/scan")}`);
      return;
    }
    if (!canShip) {
      setMessage("Barcodes are scanned by the seller when handing a package over. Customers: scan the QR code to confirm delivery.");
      return;
    }
    setBusy(true);
    setMessage(null);
    try {
      const res = await api<{ data: PackageSummary; needs_reference: boolean; message?: string }>(scanPath, { method: "POST", body: { code, ...reference } });
      setPkg(res.data);
      setShipped(!res.needs_reference);
      if (!res.needs_reference) toast.success(res.message ?? "Package marked as shipped.");
      if (res.data.carrier) setCarrier(res.data.carrier);
    } catch (err) {
      setPkg(null);
      setMessage(errorMessage(err, "Could not find this package."));
    } finally {
      setBusy(false);
      setManual("");
    }
  }

  function handle(raw: string) {
    const scan = classifyScan(raw);
    if (!scan) {
      setMessage("That isn't an Atelier package barcode or QR code.");
      return;
    }
    if (scan.kind === "qr") router.push(`/scan/${scan.token}`);
    else void lookupBarcode(scan.code);
  }

  // Keep the box focused so a USB barcode scanner can type into it straight away.
  useEffect(() => {
    if (hydrated && canShip && !pkg) inputRef.current?.focus();
  }, [hydrated, canShip, pkg]);

  useEffect(() => {
    if (!active) return;
    let stream: MediaStream | null = null;
    let stopped = false;
    let timer: ReturnType<typeof setTimeout>;

    (async () => {
      try {
        const Ctor = (window as unknown as { BarcodeDetector: DetectorCtor }).BarcodeDetector;
        const detector = new Ctor({ formats: ["qr_code", "code_128"] });
        stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: "environment" } });
        if (!videoRef.current || stopped) return;
        videoRef.current.srcObject = stream;
        await videoRef.current.play();
        const tick = async () => {
          if (stopped || !videoRef.current) return;
          try {
            const codes = await detector.detect(videoRef.current);
            const hit = codes.map((c) => c.rawValue).find((v) => classifyScan(v));
            if (hit) {
              stopped = true;
              setActive(false);
              handle(hit);
              return;
            }
          } catch {
            // keep scanning
          }
          timer = setTimeout(tick, 300);
        };
        void tick();
      } catch {
        setMessage("We couldn't open the camera. Allow camera access, or type the code printed under the barcode.");
        setActive(false);
      }
    })();

    return () => {
      stopped = true;
      clearTimeout(timer);
      stream?.getTracks().forEach((t) => t.stop());
    };
    // eslint-disable-next-line react-hooks/exhaustive-deps -- handle is stable enough for one scan session
  }, [active]);

  function submitReference(e: FormEvent) {
    e.preventDefault();
    if (!pkg) return;
    if (!carrier.trim() || !tracking.trim()) {
      toast.error("Enter the courier and the tracking or waybill number.");
      return;
    }
    void lookupBarcode(pkg.package_code, { carrier: carrier.trim(), tracking_number: tracking.trim() });
  }

  function reset() {
    setPkg(null);
    setShipped(false);
    setTracking("");
    setMessage(null);
    setTimeout(() => inputRef.current?.focus(), 50);
  }

  return (
    <main className="min-h-[70vh] bg-[var(--page-bg)] px-4 py-8">
      <div className="mx-auto max-w-md space-y-3">
        <div className="flex items-center gap-2 text-burgundy">
          <ScanLine size={20} />
          <h1 className="font-display text-xl">Scan a package</h1>
        </div>

        <section className="grid grid-cols-2 gap-2 text-[12px]">
          <div className="rounded-md bg-white p-3">
            <p className="flex items-center gap-1 font-semibold">
              <Barcode size={14} /> Barcode
            </p>
            <p className="text-muted">Seller scans when handing the package to the courier. Marks it shipped.</p>
          </div>
          <div className="rounded-md bg-white p-3">
            <p className="flex items-center gap-1 font-semibold">
              <ScanLine size={14} /> QR code
            </p>
            <p className="text-muted">Customer scans when it arrives. Confirms delivery.</p>
          </div>
        </section>

        {!pkg && (
          <>
            <section className="rounded-md bg-white p-4 text-[13px]">
              {supported ? (
                <>
                  {active && <video ref={videoRef} className="aspect-square w-full rounded-md bg-black object-cover" muted playsInline />}
                  <Button className="mt-3 w-full" variant={active ? "outline" : "primary"} onClick={() => setActive((v) => !v)}>
                    <Camera size={16} /> {active ? "Stop camera" : "Scan with camera"}
                  </Button>
                </>
              ) : (
                <p className="rounded-md bg-surface p-2.5">Customers: open your phone&apos;s camera app and point it at the QR code. Sellers: use a barcode scanner, or type the code printed under the barcode below.</p>
              )}
            </section>
            <form
              className="space-y-2 rounded-md bg-white p-4 text-[13px]"
              onSubmit={(e) => {
                e.preventDefault();
                handle(manual);
              }}
            >
              <Input
                ref={inputRef}
                label="Type or scan the code"
                value={manual}
                onChange={(e) => setManual(e.target.value)}
                placeholder="AT-LAG-12-AB12CD or the QR link"
                autoComplete="off"
                hint="A USB barcode scanner types the code here automatically."
              />
              <Button type="submit" variant="outline" className="w-full" loading={busy}>
                Open package
              </Button>
            </form>
          </>
        )}

        {message && <p className="rounded-md bg-white p-3 text-[13px] text-crimson">{message}</p>}
        {!user && hydrated && (
          <p className="rounded-md bg-white p-3 text-[13px]">
            Sellers:{" "}
            <Link href={`/login?next=${encodeURIComponent("/scan")}`} className="font-semibold text-crimson">
              sign in
            </Link>{" "}
            to scan barcodes.
          </p>
        )}

        {pkg && (
          <section className="space-y-3 rounded-md bg-white p-4 text-[13px]">
            <div className="flex items-start justify-between gap-2">
              <div>
                <p className="text-[11px] font-semibold tracking-wide text-muted uppercase">Package</p>
                <p className="font-mono text-[15px] font-bold">{pkg.package_code}</p>
                <p className="text-muted">
                  Order {pkg.order_number} · {pkg.items} item{pkg.items === 1 ? "" : "s"}
                </p>
              </div>
              <span className="rounded-full bg-surface px-2.5 py-0.5 text-xs font-semibold capitalize">{pkg.status.replace(/_/g, " ")}</span>
            </div>
            <p className="flex items-center gap-1">
              <MapPin size={13} /> {[pkg.destination.city, pkg.destination.state].filter(Boolean).join(", ")} · {paymentTypeLabel(pkg.payment_type)}
              {pkg.payment_type === "pay_on_delivery" ? ` (collect ${formatNaira(pkg.amount_to_collect)})` : ""}
            </p>

            {shipped ? (
              <div className="space-y-3">
                <p className="flex items-center gap-2 rounded-md bg-emerald-50 p-3 text-emerald-900">
                  <CheckCircle2 size={18} /> Shipped with {pkg.carrier} · {pkg.tracking_number}
                </p>
                <Button className="w-full" onClick={reset}>
                  Scan next package
                </Button>
              </div>
            ) : ["ready_to_ship", "delivery_failed"].includes(pkg.status) ? (
              <form onSubmit={submitReference} className="space-y-3">
                <p className="flex items-center gap-1.5 font-semibold">
                  <Truck size={16} /> Hand over and enter the courier reference
                </p>
                <div>
                  <Input label="Courier" list="scan-couriers" value={carrier} onChange={(e) => setCarrier(e.target.value)} placeholder="e.g. GIG Logistics" />
                  <datalist id="scan-couriers">
                    {COURIER_SUGGESTIONS.map((c) => (
                      <option key={c} value={c} />
                    ))}
                  </datalist>
                </div>
                <Input label="Tracking / waybill number" value={tracking} onChange={(e) => setTracking(e.target.value)} placeholder="e.g. GIG-123456" />
                <Button type="submit" className="w-full" loading={busy}>
                  Mark as shipped
                </Button>
                <button type="button" onClick={reset} className="w-full text-center text-[12px] font-semibold text-muted">
                  Cancel
                </button>
              </form>
            ) : (
              <Button variant="outline" className="w-full" onClick={reset}>
                Scan another package
              </Button>
            )}
          </section>
        )}
      </div>
    </main>
  );
}
