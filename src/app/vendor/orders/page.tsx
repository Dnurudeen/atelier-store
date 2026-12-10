"use client";

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { Suspense, useState } from "react";
import { Printer, Search, ShoppingBag } from "lucide-react";
import { Tabs } from "@/components/account/account-card";
import { Panel } from "@/components/layout/dashboard-shell";
import { AppImage } from "@/components/ui/app-image";
import { EmptyState, ListSkeleton } from "@/components/ui/empty-state";
import { StatusBadge } from "@/components/ui/status-badge";
import type { SubOrder } from "@/lib/api";
import { formatDate } from "@/lib/account";
import { formatNaira } from "@/lib/utils";
import { useVendorQuery } from "@/lib/vendor";
import { VENDOR_ORDER_TABS, nextSellerStep, normalizeVendorTab, paymentTypeLabel, pendingSince, type VendorOrderTab } from "@/lib/fulfilment";

type Tab = VendorOrderTab;
type Row = SubOrder & { order: NonNullable<SubOrder["order"]> };

function OrdersInner() {
  const params = useSearchParams();
  const [tab, setTab] = useState<Tab>(normalizeVendorTab(params.get("status")));
  const [q, setQ] = useState("");
  const [query, setQuery] = useState("");
  const [page, setPage] = useState(1);
  const [now] = useState(() => Date.now());
  const { data, isLoading } = useVendorQuery<{ data: Row[]; meta: { current_page: number; last_page: number; total: number; counts: Record<string, number> } }>(
    "vendor-orders",
    `/vendor/orders?status=${tab === "all" ? "" : tab}&q=${encodeURIComponent(query)}&page=${page}`
  );
  const counts = data?.meta.counts;

  return (
    <Panel bodyClassName="">
      <Tabs
        value={tab}
        onChange={(v) => {
          setTab(v);
          setPage(1);
        }}
        tabs={VENDOR_ORDER_TABS.map((t) => ({ value: t.value, label: t.label, count: t.value === "all" ? undefined : counts?.[t.value] }))}
      />
      {tab === "ready_to_ship" && Boolean(data?.data.length) && (
        <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border bg-surface-warm px-4 py-2.5 text-[13px]">
          <span>Print the labels, hand the packages over, then submit each shipping reference.</span>
          <Link href={`/vendor/orders/labels?ids=${data?.data.map((r) => r.id).join(",")}`} className="inline-flex items-center gap-1.5 rounded-md bg-burgundy px-3 py-1.5 font-semibold text-white">
            <Printer size={14} /> Print all labels
          </Link>
        </div>
      )}
      <form
        className="flex gap-2 border-b border-border p-3"
        onSubmit={(e) => {
          e.preventDefault();
          setQuery(q.trim());
          setPage(1);
        }}
      >
        <label className="flex h-9 flex-1 items-center gap-2 rounded-md border border-border px-2.5 focus-within:border-burgundy">
          <Search size={15} className="text-muted" />
          <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Search order number or product" className="w-full bg-transparent text-sm outline-none" />
        </label>
        <button className="h-9 rounded-md bg-burgundy px-4 text-sm font-semibold text-white">Search</button>
      </form>

      {isLoading ? (
        <ListSkeleton rows={5} />
      ) : !data?.data.length ? (
        <EmptyState icon={ShoppingBag} title={tab === "pending" ? "No orders waiting for you" : "No orders here"} text="Paid and pay-on-delivery orders appear here as soon as customers check out. You'll also get a notification." />
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[720px] text-left text-[13px]">
            <thead className="bg-surface text-[11px] tracking-wide text-muted uppercase">
              <tr>
                <th className="px-4 py-2.5 font-semibold">Order</th>
                <th className="px-4 py-2.5 font-semibold">Items</th>
                <th className="px-4 py-2.5 font-semibold">Destination</th>
                <th className="px-4 py-2.5 font-semibold">Total</th>
                <th className="px-4 py-2.5 font-semibold">Status</th>
                <th className="px-4 py-2.5" />
              </tr>
            </thead>
            <tbody className="divide-y divide-border">
              {data.data.map((row) => {
                const step = nextSellerStep(row.status);
                const since = row.status === "ready_to_ship" && row.ready_to_ship_at ? row.ready_to_ship_at : row.order.created_at;
                const late = Boolean(step && step !== "reship") && new Date(since).getTime() < now - 2 * 86400000;
                return (
                  <tr key={row.id} className="hover:bg-surface/60">
                    <td className="px-4 py-3">
                      <p className="font-semibold">{row.order.order_number}</p>
                      <p className="text-muted">{formatDate(row.order.created_at, true)}</p>
                      {step && <p className={late ? "text-[11px] font-semibold text-crimson" : "text-[11px] text-muted"}>Pending since {pendingSince(since, now)}</p>}
                    </td>
                    <td className="px-4 py-3">
                      <div className="flex items-center gap-2">
                        <span className="relative h-10 w-10 shrink-0 overflow-hidden rounded bg-surface">
                          <AppImage src={row.items[0]?.image ?? row.items[0]?.product?.images?.[0]?.url} alt="" fill sizes="40px" frameClassName="absolute inset-0" />
                        </span>
                        <span className="line-clamp-2 max-w-[220px]">
                          {row.items.map((i) => `${i.quantity}× ${i.product_name}`).join(", ")}
                        </span>
                      </div>
                    </td>
                    <td className="px-4 py-3">
                      {[row.order.shipping_snapshot?.city, row.order.shipping_snapshot?.state].filter(Boolean).join(", ") || "—"}
                    </td>
                    <td className="px-4 py-3">
                      <p className="font-semibold">{formatNaira(row.total)}</p>
                      <p className={row.order.payment_method === "pay_on_delivery" ? "text-[11px] font-semibold text-amber-700" : "text-[11px] text-muted"}>
                        {paymentTypeLabel(row.order.payment_method)}
                      </p>
                    </td>
                    <td className="px-4 py-3">
                      <StatusBadge status={row.status} label={row.status === "paid" ? "To process" : undefined} />
                    </td>
                    <td className="px-4 py-3 text-right">
                      <Link href={`/vendor/orders/${row.id}`} className="rounded-md border border-border px-3 py-1.5 font-semibold hover:border-burgundy">
                        {step === "package" ? "Create package" : step === "ship" ? "Add shipping ref" : step === "reship" ? "Re-ship" : "View"}
                      </Link>
                    </td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}

      {data && data.meta.last_page > 1 && (
        <div className="flex items-center justify-center gap-3 border-t border-border p-3 text-sm">
          <button disabled={page <= 1} onClick={() => setPage((p) => p - 1)} className="rounded-md border border-border px-3 py-1.5 disabled:opacity-40">
            Previous
          </button>
          <span className="text-muted">
            Page {data.meta.current_page} of {data.meta.last_page}
          </span>
          <button disabled={page >= data.meta.last_page} onClick={() => setPage((p) => p + 1)} className="rounded-md border border-border px-3 py-1.5 disabled:opacity-40">
            Next
          </button>
        </div>
      )}
    </Panel>
  );
}

export default function VendorOrdersPage() {
  return (
    <Suspense fallback={<ListSkeleton />}>
      <OrdersInner />
    </Suspense>
  );
}
