"use client";

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { Suspense } from "react";
import { useQuery } from "@tanstack/react-query";
import { Printer, Tag } from "lucide-react";
import { Button } from "@/components/ui/button";
import { EmptyState, ListSkeleton } from "@/components/ui/empty-state";
import { ShippingLabel } from "@/components/vendor/shipping-label";
import { api, errorMessage } from "@/lib/api";
import type { ShippingLabelData } from "@/lib/vendor";
import { useAuthStore } from "@/store/auth";

function LabelsInner() {
  const params = useSearchParams();
  const token = useAuthStore((s) => s.token);
  const ids = (params.get("ids") ?? "")
    .split(",")
    .map((v) => Number.parseInt(v, 10))
    .filter((v) => Number.isInteger(v) && v > 0)
    .slice(0, 50);

  const { data, isLoading, error } = useQuery({
    queryKey: ["vendor-labels", token, ids.join(",")],
    enabled: Boolean(token) && ids.length > 0,
    queryFn: async () => {
      const results = await Promise.allSettled(ids.map((id) => api<{ data: ShippingLabelData }>(`/vendor/orders/${id}/label`)));
      return {
        labels: results.flatMap((r) => (r.status === "fulfilled" ? [r.value.data] : [])),
        failed: results.filter((r) => r.status === "rejected").map((r) => errorMessage((r as PromiseRejectedResult).reason, "Label unavailable")),
      };
    },
  });

  if (!ids.length) return <EmptyState icon={Tag} title="No labels selected" text="Open an order that's ready to ship to print its label." />;
  if (isLoading) return <ListSkeleton rows={3} />;
  if (error || !data) return <p className="rounded-md bg-white p-6 text-sm">{errorMessage(error, "Could not load labels.")}</p>;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2 rounded-md bg-white p-3 print:hidden">
        <div className="text-[13px]">
          <p className="font-semibold">
            {data.labels.length} label{data.labels.length === 1 ? "" : "s"} ready
          </p>
          <p className="text-muted">Print on A6 or A4 paper and stick each label on its package. The QR code is scanned when it ships and when it&apos;s delivered.</p>
          {data.failed.length > 0 && <p className="text-crimson">{data.failed.length} could not be loaded: {data.failed[0]}</p>}
        </div>
        <div className="flex gap-2">
          <Link href="/vendor/orders?status=ready_to_ship" className="inline-flex h-9 items-center rounded-md border border-border px-3 text-sm font-semibold">
            Back
          </Link>
          <Button size="sm" onClick={() => window.print()} disabled={!data.labels.length}>
            <Printer size={15} /> Print
          </Button>
        </div>
      </div>
      <div className="grid gap-4 lg:grid-cols-2 print:block print:space-y-0">
        {data.labels.map((label) => (
          <ShippingLabel key={label.id} label={label} />
        ))}
      </div>
    </div>
  );
}

export default function VendorLabelsPage() {
  return (
    <Suspense fallback={<ListSkeleton rows={3} />}>
      <LabelsInner />
    </Suspense>
  );
}
