"use client";

import Link from "next/link";
import { useState } from "react";
import { ReceiptText } from "lucide-react";
import { Panel } from "@/components/layout/dashboard-shell";
import { EmptyState, ListSkeleton } from "@/components/ui/empty-state";
import { formatDate } from "@/lib/account";
import { cn, formatNaira } from "@/lib/utils";
import { useVendorQuery, type VendorTransaction } from "@/lib/vendor";

const TYPES: { value: string; label: string }[] = [
  { value: "", label: "All transactions" },
  { value: "sale", label: "Delivered orders" },
  { value: "commission", label: "Commission" },
  { value: "cod", label: "Cash collected on delivery" },
  { value: "clawback", label: "Returns (after payout)" },
  { value: "shipping_kept", label: "Shipping fees kept" },
  { value: "return", label: "Partial returns" },
  { value: "sponsored", label: "Sponsored ads" },
  { value: "payout", label: "Payouts" },
];

type Response = {
  data: VendorTransaction[];
  meta: { current_page: number; last_page: number; total: number; balance: number; cod_collected: number; awaiting_delivery: number };
};

export default function VendorTransactionsPage() {
  const [type, setType] = useState("");
  const [page, setPage] = useState(1);
  const { data, isLoading } = useVendorQuery<Response>("vendor-transactions", `/vendor/transactions?type=${type}&page=${page}`);
  const meta = data?.meta;

  return (
    <div className="space-y-3">
      <div className="grid gap-3 sm:grid-cols-3">
        <div className="rounded-md bg-white p-4">
          <p className="text-[12px] text-muted">Balance (next statement)</p>
          <p className={cn("mt-1 text-xl font-bold", (meta?.balance ?? 0) < 0 ? "text-crimson" : "text-foreground")}>{meta ? formatNaira(meta.balance) : "—"}</p>
          {(meta?.balance ?? 0) < 0 && <p className="text-[11px] text-muted">Commission owed on pay-on-delivery sales is deducted from your next earnings.</p>}
        </div>
        <div className="rounded-md bg-white p-4">
          <p className="text-[12px] text-muted">Awaiting delivery confirmation</p>
          <p className="mt-1 text-xl font-bold">{meta ? formatNaira(meta.awaiting_delivery) : "—"}</p>
          <p className="text-[11px] text-muted">Released when the customer scans the label or confirms receipt.</p>
        </div>
        <div className="rounded-md bg-white p-4">
          <p className="text-[12px] text-muted">Cash collected on delivery (unsettled)</p>
          <p className="mt-1 text-xl font-bold">{meta ? formatNaira(meta.cod_collected) : "—"}</p>
          <p className="text-[11px] text-muted">
            See <Link href="/vendor/statements" className="font-semibold text-burgundy">earnings &amp; payouts</Link> for statements.
          </p>
        </div>
      </div>

      <Panel
        title="Transactions"
        action={
          <select
            value={type}
            onChange={(e) => {
              setType(e.target.value);
              setPage(1);
            }}
            className="h-8 rounded-md border border-border bg-white px-2 text-[13px]"
            aria-label="Filter transactions"
          >
            {TYPES.map((t) => (
              <option key={t.value} value={t.value}>
                {t.label}
              </option>
            ))}
          </select>
        }
        bodyClassName=""
      >
        {isLoading ? (
          <ListSkeleton rows={5} />
        ) : !data?.data.length ? (
          <EmptyState icon={ReceiptText} title="No transactions yet" text="Earnings appear here as soon as a delivery is confirmed." />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[640px] text-left text-[13px]">
              <thead className="bg-surface text-[11px] tracking-wide text-muted uppercase">
                <tr>
                  <th className="px-4 py-2.5 font-semibold">Date</th>
                  <th className="px-4 py-2.5 font-semibold">Description</th>
                  <th className="px-4 py-2.5 font-semibold">Reference</th>
                  <th className="px-4 py-2.5 font-semibold">Status</th>
                  <th className="px-4 py-2.5 text-right font-semibold">Amount</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-border">
                {data.data.map((row, i) => (
                  <tr key={`${row.type}-${row.reference}-${i}`}>
                    <td className="px-4 py-3 whitespace-nowrap text-muted">{row.date ? formatDate(row.date) : "—"}</td>
                    <td className="px-4 py-3">
                      <p className="font-medium">{row.label}</p>
                      {row.note && <p className="text-[11px] text-muted">{row.note}</p>}
                    </td>
                    <td className="px-4 py-3">
                      <Link href={row.link} className="font-semibold text-burgundy hover:underline">
                        {row.reference ?? "—"}
                      </Link>
                    </td>
                    <td className="px-4 py-3 text-[12px]">{row.type === "payout" ? "Paid out" : row.settled ? "On a statement" : "Pending"}</td>
                    <td className={cn("px-4 py-3 text-right font-semibold whitespace-nowrap", row.amount < 0 ? "text-crimson" : "text-emerald-700")}>
                      {row.amount < 0 ? "−" : "+"}
                      {formatNaira(Math.abs(row.amount))}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {meta && meta.last_page > 1 && (
          <div className="flex items-center justify-center gap-3 border-t border-border p-3 text-sm">
            <button disabled={page <= 1} onClick={() => setPage((p) => p - 1)} className="rounded-md border border-border px-3 py-1.5 disabled:opacity-40">
              Previous
            </button>
            <span className="text-muted">
              Page {meta.current_page} of {meta.last_page}
            </span>
            <button disabled={page >= meta.last_page} onClick={() => setPage((p) => p + 1)} className="rounded-md border border-border px-3 py-1.5 disabled:opacity-40">
              Next
            </button>
          </div>
        )}
      </Panel>
    </div>
  );
}
