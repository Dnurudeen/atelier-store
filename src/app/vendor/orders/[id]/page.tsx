"use client";

import Link from "next/link";
import { useParams } from "next/navigation";
import { useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { AlertTriangle, Building2, Check, Lock, MapPin, Package, Phone, Printer, Truck } from "lucide-react";
import { Panel } from "@/components/layout/dashboard-shell";
import { AppImage } from "@/components/ui/app-image";
import { Button } from "@/components/ui/button";
import { ListSkeleton } from "@/components/ui/empty-state";
import { ImageUploader } from "@/components/ui/image-uploader";
import { Input } from "@/components/ui/input";
import { Modal } from "@/components/ui/modal";
import { StatusBadge } from "@/components/ui/status-badge";
import { toast } from "@/components/ui/toast";
import { api, errorMessage, type ShipmentProvider, type Store, type SubOrder } from "@/lib/api";
import { formatDate } from "@/lib/account";
import { CONFIRMED_BY_LABEL, COURIER_SUGGESTIONS, canPrintLabel, nextSellerStep, paymentTypeLabel, pendingSince } from "@/lib/fulfilment";
import { cn, formatNaira } from "@/lib/utils";
import { useVendorQuery } from "@/lib/vendor";

type Detail = SubOrder & { order: NonNullable<SubOrder["order"]> };

const STEPS = [
  { key: "pending", label: "Pending" },
  { key: "ready_to_ship", label: "Ready to ship" },
  { key: "shipped", label: "Shipped" },
  { key: "delivered", label: "Delivered" },
];

function stepIndex(status: string) {
  if (status === "ready_to_ship") return 1;
  if (status === "shipped" || status === "delivery_failed") return 2;
  if (status === "delivered" || status === "completed" || status === "returned") return 3;
  return 0;
}

export default function VendorOrderDetailPage() {
  const { id } = useParams<{ id: string }>();
  const client = useQueryClient();
  const { data, isLoading, error } = useVendorQuery<{ data: Detail; store: Pick<Store, "id" | "name" | "location"> }>("vendor-order", `/vendor/orders/${id}`);
  const step = data ? nextSellerStep(data.data.status) : null;
  const providers = useVendorQuery<{ data: ShipmentProvider[] }>("vendor-shipment-providers", "/vendor/shipment-providers", step === "package");

  const [provider, setProvider] = useState<number | "own" | null>(null);
  const [carrier, setCarrier] = useState("");
  const [tracking, setTracking] = useState("");
  const [proof, setProof] = useState<string[]>([]);
  const [modal, setModal] = useState<"cancel" | "failed" | null>(null);
  const [reason, setReason] = useState("");
  const [busy, setBusy] = useState(false);
  const [now] = useState(() => Date.now());

  if (isLoading) return <ListSkeleton rows={4} />;
  if (error || !data) return <p className="rounded-md bg-white p-6 text-sm">Order not found. <Link href="/vendor/orders" className="font-semibold text-crimson">Back to orders</Link></p>;

  const sub = data.data;
  const address = sub.order.shipping_snapshot;
  const cod = sub.order.payment_method === "pay_on_delivery";
  const canCancel = (sub.allowed_transitions ?? []).includes("cancelled");
  const current = stepIndex(sub.status);
  const overdue = sub.status === "ready_to_ship" && sub.ready_to_ship_at && new Date(sub.ready_to_ship_at).getTime() < now - 2 * 86400000;

  function refresh() {
    void client.invalidateQueries({ queryKey: ["vendor-order"] });
    void client.invalidateQueries({ queryKey: ["vendor-orders"] });
    void client.invalidateQueries({ queryKey: ["vendor-overview"] });
  }

  async function run(fn: () => Promise<unknown>, success: string, fallback: string) {
    setBusy(true);
    try {
      await fn();
      toast.success(success);
      setModal(null);
      refresh();
      return true;
    } catch (err) {
      toast.error(errorMessage(err, fallback));
      return false;
    } finally {
      setBusy(false);
    }
  }

  function createPackage() {
    if (!provider) {
      toast.error("Choose a drop-off centre or your own courier.");
      return;
    }
    const body = provider === "own" ? { shipping_method: "seller_courier" } : { shipment_provider_id: provider };
    void run(() => api(`/vendor/orders/${sub.id}/package`, { method: "POST", body }), "Package created. Print the label and stick it on the parcel.", "Could not create the package.");
  }

  function submitReference() {
    const c = carrier.trim() || sub.shipping_carrier || "";
    const t = tracking.trim();
    if (!c || !t) {
      toast.error("Enter the courier and the tracking or waybill number.");
      return;
    }
    void run(
      () => api(`/vendor/orders/${sub.id}/ship`, { method: "POST", body: { carrier: c, tracking_number: t, proof_url: proof[0] } }),
      "Shipping reference saved. The order is now shipped.",
      "Could not mark the order as shipped."
    ).then((ok) => ok && (setTracking(""), setProof([])));
  }

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <Link href="/vendor/orders" className="text-sm font-semibold text-burgundy">
          ← All orders
        </Link>
        <div className="flex flex-wrap gap-2">
          {canPrintLabel(sub.status) && (
            <Link href={`/vendor/orders/labels?ids=${sub.id}`} className="inline-flex h-9 items-center gap-1.5 rounded-md border border-border bg-white px-3 text-sm font-semibold hover:border-burgundy hover:text-burgundy">
              <Printer size={15} /> Print label
            </Link>
          )}
          {canCancel && (
            <Button size="sm" variant="outline" className="border-crimson text-crimson" onClick={() => setModal("cancel")}>
              Cancel order
            </Button>
          )}
        </div>
      </div>

      <Panel
        title={
          <span className="flex flex-wrap items-center gap-2">
            Order {sub.order.order_number} <StatusBadge status={sub.status} label={sub.status === "paid" ? "To process" : undefined} />
            <StatusBadge status={cod ? "cod_pending" : "success"} label={paymentTypeLabel(sub.order.payment_method)} />
          </span>
        }
        bodyClassName="p-4"
      >
        <ol className="flex items-center gap-1 text-[12px]" aria-label="Fulfilment progress">
          {STEPS.map((s, i) => (
            <li key={s.key} className="flex flex-1 items-center gap-1">
              <span className={cn("flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-[11px] font-bold", i <= current ? "bg-burgundy text-white" : "bg-surface text-muted ring-1 ring-border")}>
                {i < current ? <Check size={13} /> : i + 1}
              </span>
              <span className={cn("hidden sm:inline", i <= current ? "font-semibold" : "text-muted")}>{s.label}</span>
              {i < STEPS.length - 1 && <span className={cn("mx-1 h-px flex-1", i < current ? "bg-burgundy" : "bg-border")} />}
            </li>
          ))}
        </ol>
        {sub.status === "delivery_failed" && (
          <p className="mt-3 flex items-start gap-2 rounded-md bg-rose-50 p-3 text-[13px] text-rose-900">
            <AlertTriangle size={16} className="mt-0.5 shrink-0" />
            Delivery attempt {sub.delivery_attempts ?? 1} failed{sub.delivery_failure_reason ? `: ${sub.delivery_failure_reason}` : "."} Re-ship with a new reference below, or Atelier will arrange the return to you.
          </p>
        )}
      </Panel>

      {step === "package" && (
        <Panel title="1. Create package" bodyClassName="space-y-3 p-4 text-[13px]">
          <p className="text-muted">
            Pending since {pendingSince(sub.order.created_at, now)}. Choose where you&apos;ll hand the package over. Creating the package generates its shipping label, with a QR code that is scanned when it ships and when it is delivered.
          </p>
          {providers.isLoading ? (
            <ListSkeleton rows={2} />
          ) : (
            <div className="grid gap-2 sm:grid-cols-2">
              {(providers.data?.data ?? []).map((p) => (
                <label key={p.id} className={cn("flex cursor-pointer gap-2 rounded-md border p-3", provider === p.id ? "border-burgundy bg-surface-warm" : "border-border")}>
                  <input type="radio" name="provider" className="mt-1 accent-burgundy" checked={provider === p.id} onChange={() => setProvider(p.id)} />
                  <span>
                    <span className="flex items-center gap-1 font-semibold">
                      <Building2 size={14} /> {p.name}
                    </span>
                    {p.address && <span className="block text-muted">{[p.address, p.state].filter(Boolean).join(", ")}</span>}
                    {p.opening_hours && <span className="block text-muted">{p.opening_hours}</span>}
                    {cod && !p.supports_pay_on_delivery && <span className="block font-semibold text-amber-700">Doesn&apos;t collect cash on delivery</span>}
                  </span>
                </label>
              ))}
              <label className={cn("flex cursor-pointer gap-2 rounded-md border p-3", provider === "own" ? "border-burgundy bg-surface-warm" : "border-border")}>
                <input type="radio" name="provider" className="mt-1 accent-burgundy" checked={provider === "own"} onChange={() => setProvider("own")} />
                <span>
                  <span className="flex items-center gap-1 font-semibold">
                    <Truck size={14} /> My own courier or rider
                  </span>
                  <span className="block text-muted">You book the delivery and submit its tracking reference.</span>
                </span>
              </label>
            </div>
          )}
          <Button onClick={createPackage} loading={busy}>
            <Package size={15} /> Create package &amp; print label
          </Button>
        </Panel>
      )}

      {(step === "ship" || step === "reship") && (
        <Panel title={step === "ship" ? "2. Ship and submit the shipping reference" : "Re-ship the package"} bodyClassName="space-y-3 p-4 text-[13px]">
          {overdue && (
            <p className="flex items-start gap-2 rounded-md bg-rose-50 p-3 text-rose-900">
              <AlertTriangle size={16} className="mt-0.5 shrink-0" /> This package has been ready for over 2 days. Ship it today to protect your seller score.
            </p>
          )}
          <p className="text-muted">
            Stick the printed label on the parcel{sub.shipment_provider ? ` and drop it at ${sub.shipment_provider.name}` : " and hand it to your courier"}. Then submit the courier&apos;s reference here, or scan the label&apos;s barcode on the Scan page. The QR code is for your customer to confirm delivery.
          </p>
          <div className="grid gap-3 sm:grid-cols-2">
            <div>
              <Input label="Courier" list="courier-suggestions" placeholder="e.g. GIG Logistics" value={carrier || (step === "reship" ? sub.shipping_carrier ?? "" : "")} onChange={(e) => setCarrier(e.target.value)} required />
              <datalist id="courier-suggestions">
                {COURIER_SUGGESTIONS.map((c) => (
                  <option key={c} value={c} />
                ))}
              </datalist>
            </div>
            <Input label="Tracking / waybill number" placeholder="e.g. GIG-123456" value={tracking} onChange={(e) => setTracking(e.target.value)} required hint="The customer sees this on their order." />
          </div>
          <div>
            <p className="mb-1 text-[13px] font-medium text-foreground/80">Proof of handover (optional)</p>
            <ImageUploader value={proof} onChange={setProof} purpose="shipment" max={1} hint="A photo of the waybill or drop-off receipt." />
          </div>
          <Button onClick={submitReference} loading={busy}>
            <Truck size={15} /> Mark as shipped
          </Button>
        </Panel>
      )}

      {sub.status === "shipped" && (
        <Panel title="3. Waiting for delivery" bodyClassName="flex flex-wrap items-center justify-between gap-3 p-4 text-[13px]">
          <p className="max-w-xl text-muted">
            Shipped with <strong className="text-foreground">{sub.shipping_carrier ?? "courier"}</strong> · {sub.tracking_number}. Your earning is released when the customer scans the label or confirms receipt (or automatically after the confirmation window).
            {cod && ` The courier collects ${formatNaira(sub.cod_amount ?? 0)} from the customer.`}
          </p>
          <Button variant="outline" size="sm" onClick={() => setModal("failed")}>
            Report failed delivery
          </Button>
        </Panel>
      )}

      <Panel title="Shipment" bodyClassName="grid gap-4 p-4 md:grid-cols-3">
        <div className="text-[13px]">
          <p className="text-[11px] font-semibold tracking-wide text-muted uppercase">Timeline</p>
          <p>Placed {formatDate(sub.order.created_at, true)}</p>
          {sub.ready_to_ship_at && <p className="text-muted">Packed {formatDate(sub.ready_to_ship_at, true)}</p>}
          {sub.shipped_at && <p className="text-muted">Shipped {formatDate(sub.shipped_at, true)}</p>}
          {sub.delivered_at && (
            <p className="text-muted">
              Delivered {formatDate(sub.delivered_at, true)}
              {sub.delivery_confirmed_by && ` · ${CONFIRMED_BY_LABEL[sub.delivery_confirmed_by] ?? ""}`}
            </p>
          )}
          {sub.package_code && <p className="mt-1 font-mono text-[12px]">{sub.package_code}</p>}
          {sub.tracking_number && (
            <p className="mt-1 flex items-center gap-1">
              <Truck size={14} /> {sub.shipping_carrier ? `${sub.shipping_carrier} · ` : ""}
              {sub.tracking_number}
            </p>
          )}
          {sub.cancel_reason && <p className="mt-1 text-crimson">Cancelled: {sub.cancel_reason}</p>}
        </div>
        <div className="text-[13px]">
          <p className="text-[11px] font-semibold tracking-wide text-muted uppercase">Ship to</p>
          {sub.buyer_contact_visible && address?.full_name ? (
            <>
              <p className="font-semibold">{address.full_name}</p>
              <p className="flex gap-1">
                <MapPin size={14} className="mt-0.5 shrink-0 text-muted" />
                {address.address_line}, {address.city}, {address.state}
              </p>
              <p className="flex items-center gap-1">
                <Phone size={14} className="text-muted" /> {address.phone}
              </p>
            </>
          ) : (
            <>
              <p className="flex gap-1 font-semibold">
                <MapPin size={14} className="mt-0.5 shrink-0 text-muted" />
                {[address?.city, address?.state].filter(Boolean).join(", ") || "Nigeria"}
              </p>
              <p className="mt-1 flex gap-1 text-muted">
                <Lock size={13} className="mt-0.5 shrink-0" /> The customer&apos;s name, phone and address are printed on the shipping label once you create the package.
              </p>
            </>
          )}
        </div>
        <div className="text-[13px]">
          <p className="text-[11px] font-semibold tracking-wide text-muted uppercase">Your earnings</p>
          <dl className="space-y-0.5">
            <div className="flex justify-between"><dt className="text-muted">Items</dt><dd>{formatNaira(sub.subtotal)}</dd></div>
            <div className="flex justify-between"><dt className="text-muted">Shipping fee</dt><dd>{formatNaira(sub.shipping_fee)}</dd></div>
            <div className="flex justify-between"><dt className="text-muted">Commission</dt><dd>-{formatNaira(sub.commission ?? 0)}</dd></div>
            <div className="flex justify-between border-t border-border pt-1 font-bold"><dt>You receive</dt><dd>{formatNaira(sub.vendor_earning ?? 0)}</dd></div>
            {cod && (
              <div className="flex justify-between pt-1 text-amber-800"><dt>Collect on delivery</dt><dd className="font-semibold">{formatNaira(sub.cod_amount ?? 0)}</dd></div>
            )}
          </dl>
        </div>
      </Panel>

      <Panel title="Items to pack" bodyClassName="divide-y divide-border">
        {sub.items.map((item) => (
          <div key={item.id} className="flex items-center gap-3 px-4 py-3 text-[13px]">
            <span className="relative h-14 w-14 shrink-0 overflow-hidden rounded bg-surface">
              <AppImage src={item.image ?? item.product?.images?.[0]?.url} alt="" fill sizes="56px" frameClassName="absolute inset-0" />
            </span>
            <div className="min-w-0 flex-1">
              <p className="font-medium">{item.product_name}</p>
              <p className="text-muted">
                {item.variant_name ? `${item.variant_name} · ` : ""}
                SKU {item.variant?.sku || item.product?.sku || "—"}
              </p>
            </div>
            <span className="text-lg font-bold">×{item.quantity}</span>
            <span className="w-24 text-right">{formatNaira(item.total)}</span>
          </div>
        ))}
      </Panel>

      {sub.returns && sub.returns.length > 0 && (
        <Panel title="Return requests" action={<Link href="/vendor/returns" className="text-[13px] font-semibold text-crimson">Manage returns</Link>} bodyClassName="divide-y divide-border">
          {sub.returns.map((r) => (
            <div key={r.id} className="flex items-center justify-between px-4 py-2.5 text-[13px]">
              <span>
                {r.quantity} × item · {r.reason_label}
              </span>
              <StatusBadge status={r.status} />
            </div>
          ))}
        </Panel>
      )}

      <Modal
        open={modal !== null}
        onClose={() => setModal(null)}
        title={modal === "cancel" ? "Cancel order" : "Report failed delivery"}
        size="sm"
        footer={
          <>
            <Button variant="outline" onClick={() => setModal(null)}>
              Back
            </Button>
            <Button
              loading={busy}
              onClick={() => {
                if (!reason) {
                  toast.error("Choose a reason.");
                  return;
                }
                void (modal === "cancel"
                  ? run(() => api(`/vendor/orders/${sub.id}`, { method: "PUT", body: { status: "cancelled", reason } }), "Order cancelled.", "Could not cancel the order.")
                  : run(() => api(`/vendor/orders/${sub.id}/delivery-failed`, { method: "POST", body: { reason } }), "Failed delivery recorded. The customer has been told.", "Could not update the order.")
                ).then(() => setReason(""));
              }}
            >
              Confirm
            </Button>
          </>
        }
      >
        <div className="space-y-2 text-sm">
          <p>
            {modal === "cancel"
              ? cod
                ? "The stock is restored. Frequent cancellations lower your seller score."
                : "The customer is refunded in full and the stock is restored. Frequent cancellations lower your seller score."
              : "The customer is notified. You can re-ship with a new tracking reference afterwards."}
          </p>
          <select value={reason} onChange={(e) => setReason(e.target.value)} className="h-10 w-full rounded-md border border-border px-2" aria-label="Reason">
            <option value="">Choose a reason</option>
            {(modal === "cancel"
              ? ["Out of stock", "Item damaged before shipping", "Pricing error", "Other"]
              : ["Customer unreachable", "Address not found", "Customer refused the package", "Customer couldn't pay on delivery", "Other"]
            ).map((r) => (
              <option key={r}>{r}</option>
            ))}
          </select>
        </div>
      </Modal>
    </div>
  );
}
