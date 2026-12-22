"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useState } from "react";
import { useQuery, useQueryClient } from "@tanstack/react-query";
import { CheckCircle2, MapPin, PackageCheck, ScanLine, Truck } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { StatusBadge } from "@/components/ui/status-badge";
import { toast } from "@/components/ui/toast";
import { api, errorMessage } from "@/lib/api";
import { COURIER_SUGGESTIONS } from "@/lib/fulfilment";
import { formatNaira } from "@/lib/utils";
import { useAuthStore } from "@/store/auth";

type ScanView = {
  package_code: string;
  status: string;
  sold_by: string | null;
  destination: { city: string | null; state: string | null };
  payment_type: "prepaid" | "pay_on_delivery";
  carrier: string | null;
  tracking_number: string | null;
  shipped_at: string | null;
  delivered_at: string | null;
  viewer_role: "seller" | "buyer" | "admin" | null;
  signed_in: boolean;
  actions: ("ship" | "deliver" | "fail")[];
  amount_to_collect: number | null;
  order_id: number | null;
  sub_order_id: number | null;
};

/**
 * Opened by scanning the QR code on a package label with any phone camera.
 * The customer confirms delivery here. Sellers ship by scanning the label's barcode on /scan.
 */
export default function ScanPackagePage() {
  const { token } = useParams<{ token: string }>();
  const auth = useAuthStore((s) => s.token);
  const hydrated = useAuthStore((s) => s.hydrated);
  const client = useQueryClient();
  const [carrier, setCarrier] = useState("");
  const [tracking, setTracking] = useState("");
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);

  const { data, isLoading, error } = useQuery({
    queryKey: ["scan", token, auth],
    enabled: hydrated,
    queryFn: async () => (await api<{ data: ScanView }>(`/shipments/${encodeURIComponent(token)}`)).data,
    retry: false,
  });

  async function act(action: "ship" | "deliver" | "fail") {
    if (action === "ship" && (!(carrier.trim() || data?.carrier) || !(tracking.trim() || data?.tracking_number))) {
      toast.error("Enter the courier and the tracking or waybill number.");
      return;
    }
    if (action === "fail" && !reason) {
      toast.error("Choose why the delivery failed.");
      return;
    }
    setBusy(true);
    try {
      const res = await api<{ data: ScanView }>(`/shipments/${encodeURIComponent(token)}/scan`, {
        method: "POST",
        body: {
          action,
          carrier: carrier.trim() || undefined,
          tracking_number: tracking.trim() || undefined,
          reason: reason || undefined,
        },
      });
      client.setQueryData(["scan", token, auth], res.data);
      toast.success(action === "deliver" ? "Delivery confirmed. Thank you!" : action === "ship" ? "Package marked as shipped." : "Failed delivery recorded.");
    } catch (err) {
      toast.error(errorMessage(err, "Could not update this package."));
    } finally {
      setBusy(false);
    }
  }

  const next = `/scan/${encodeURIComponent(token)}`;

  return (
    <main className="min-h-[70vh] bg-[var(--page-bg)] px-4 py-8">
      <div className="mx-auto max-w-md space-y-3">
        <div className="flex items-center gap-2 text-burgundy">
          <ScanLine size={20} />
          <h1 className="font-display text-xl">Package scan</h1>
        </div>

        {isLoading || !hydrated ? (
          <div className="skeleton h-48 rounded-md" />
        ) : error || !data ? (
          <section className="rounded-md bg-white p-6 text-sm">
            <p className="font-semibold">We couldn&apos;t find this package.</p>
            <p className="mt-1 text-muted">Check that you scanned an Atelier shipping label, or enter the code on the scan page.</p>
            <Link href="/scan" className="mt-4 inline-flex font-semibold text-crimson">
              Open the scanner
            </Link>
          </section>
        ) : (
          <>
            <section className="rounded-md bg-white p-4 text-[13px]">
              <div className="flex items-start justify-between gap-2">
                <div>
                  <p className="text-[11px] font-semibold tracking-wide text-muted uppercase">Package</p>
                  <p className="font-mono text-[15px] font-bold">{data.package_code}</p>
                </div>
                <StatusBadge status={data.status} />
              </div>
              <dl className="mt-3 space-y-1.5">
                {data.sold_by && (
                  <div className="flex justify-between gap-3">
                    <dt className="text-muted">Sold by</dt>
                    <dd className="font-medium">{data.sold_by}</dd>
                  </div>
                )}
                <div className="flex justify-between gap-3">
                  <dt className="text-muted">Going to</dt>
                  <dd className="flex items-center gap-1 font-medium">
                    <MapPin size={13} /> {[data.destination.city, data.destination.state].filter(Boolean).join(", ")}
                  </dd>
                </div>
                <div className="flex justify-between gap-3">
                  <dt className="text-muted">Payment</dt>
                  <dd className="font-medium">
                    {data.payment_type === "pay_on_delivery" ? `Pay on delivery${data.amount_to_collect ? ` · ${formatNaira(data.amount_to_collect)}` : ""}` : "Prepaid"}
                  </dd>
                </div>
                {data.carrier && (
                  <div className="flex justify-between gap-3">
                    <dt className="text-muted">Courier</dt>
                    <dd className="font-medium">
                      {data.carrier}
                      {data.tracking_number ? ` · ${data.tracking_number}` : ""}
                    </dd>
                  </div>
                )}
              </dl>
            </section>

            {!data.signed_in && (
              <section className="rounded-md bg-white p-4 text-[13px]">
                <p className="font-semibold">Sign in to update this package</p>
                <p className="mt-1 text-muted">Customers sign in to confirm they received it. Sellers sign in to mark it as shipped.</p>
                <Link href={`/login?next=${encodeURIComponent(next)}`} className="mt-3 inline-flex rounded-md bg-crimson px-4 py-2 font-semibold text-white">
                  Sign in
                </Link>
              </section>
            )}

            {data.signed_in && !data.viewer_role && (
              <p className="rounded-md bg-white p-4 text-[13px] text-muted">This package belongs to another account. Only its customer or seller can update it.</p>
            )}

            {data.actions.includes("deliver") && (
              <section className="rounded-md bg-white p-4 text-[13px]">
                <p className="flex items-center gap-1.5 font-semibold">
                  <PackageCheck size={16} /> Did you receive this package?
                </p>
                <p className="mt-1 text-muted">
                  Check the contents with the delivery agent first
                  {data.payment_type === "pay_on_delivery" && data.amount_to_collect ? `, then pay ${formatNaira(data.amount_to_collect)}` : ""}. Confirming releases payment to the seller.
                </p>
                <Button className="mt-3 w-full" loading={busy} onClick={() => void act("deliver")}>
                  Yes, I received it
                </Button>
                {data.viewer_role === "buyer" && data.order_id && (
                  <Link href={`/account/orders/${data.order_id}`} className="mt-2 block text-center font-semibold text-burgundy">
                    Something wrong? View your order
                  </Link>
                )}
              </section>
            )}

            {data.actions.includes("ship") && (
              <section className="space-y-3 rounded-md bg-white p-4 text-[13px]">
                <p className="flex items-center gap-1.5 font-semibold">
                  <Truck size={16} /> Hand over and submit the shipping reference
                </p>
                <div>
                  <Input label="Courier" list="scan-couriers" value={carrier || data.carrier || ""} onChange={(e) => setCarrier(e.target.value)} placeholder="e.g. GIG Logistics" />
                  <datalist id="scan-couriers">
                    {COURIER_SUGGESTIONS.map((c) => (
                      <option key={c} value={c} />
                    ))}
                  </datalist>
                </div>
                <Input label="Tracking / waybill number" value={tracking} onChange={(e) => setTracking(e.target.value)} placeholder={data.tracking_number ?? "e.g. GIG-123456"} />
                <Button className="w-full" loading={busy} onClick={() => void act("ship")}>
                  Mark as shipped
                </Button>
              </section>
            )}

            {data.actions.includes("fail") && (
              <section className="space-y-2 rounded-md bg-white p-4 text-[13px]">
                <p className="font-semibold">Delivery attempt failed?</p>
                <select value={reason} onChange={(e) => setReason(e.target.value)} className="h-10 w-full rounded-md border border-border px-2" aria-label="Failure reason">
                  <option value="">Choose a reason</option>
                  {["Customer unreachable", "Address not found", "Customer refused the package", "Customer couldn't pay on delivery", "Other"].map((r) => (
                    <option key={r}>{r}</option>
                  ))}
                </select>
                <Button variant="outline" className="w-full" loading={busy} onClick={() => void act("fail")}>
                  Record failed delivery
                </Button>
              </section>
            )}

            {data.viewer_role === "seller" && ["ready_to_ship", "delivery_failed"].includes(data.status) && (
              <section className="space-y-2 rounded-md bg-white p-4 text-[13px]">
                <p className="font-semibold">This QR code is for your customer</p>
                <p className="text-muted">They scan it to confirm delivery. To mark the package as shipped, scan the label&apos;s barcode instead.</p>
                <Link href="/scan" className="inline-flex rounded-md bg-crimson px-4 py-2 font-semibold text-white">
                  Scan the barcode
                </Link>
              </section>
            )}

            {data.viewer_role && data.actions.length === 0 && !(data.viewer_role === "seller" && ["ready_to_ship", "delivery_failed"].includes(data.status)) && (
              <section className="flex items-start gap-2 rounded-md bg-white p-4 text-[13px]">
                <CheckCircle2 size={18} className="mt-0.5 shrink-0 text-emerald-700" />
                <div>
                  <p className="font-semibold">Nothing to do right now</p>
                  <p className="text-muted">
                    {data.status === "delivered"
                      ? "This package has been delivered."
                      : data.status === "shipped"
                        ? "It's on its way. The customer confirms when it arrives."
                        : "This package isn't ready to ship yet."}
                  </p>
                  {data.viewer_role === "seller" && data.sub_order_id && (
                    <Link href={`/vendor/orders/${data.sub_order_id}`} className="mt-2 inline-flex font-semibold text-burgundy">
                      Open in Seller Center
                    </Link>
                  )}
                </div>
              </section>
            )}
          </>
        )}
      </div>
    </main>
  );
}
