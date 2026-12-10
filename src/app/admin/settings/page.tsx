"use client";

import { FormEvent, useState } from "react";
import { Building2, Trash2 } from "lucide-react";
import { Panel } from "@/components/layout/dashboard-shell";
import { Button } from "@/components/ui/button";
import { ListSkeleton } from "@/components/ui/empty-state";
import { Input } from "@/components/ui/input";
import { useAdmin, useAdminAction, type Page } from "@/lib/admin";
import type { ShipmentProvider } from "@/lib/api";

type Settings = {
  commission_rate: number;
  support_email: string | null;
  support_phone: string | null;
  announcement: string | null;
  pay_on_delivery_enabled: boolean;
  auto_confirm_days: number;
};

function SettingsForm({ initial }: { initial: Settings }) {
  const action = useAdminAction();
  const [form, setForm] = useState({
    commission_rate: String(initial.commission_rate),
    support_email: initial.support_email ?? "",
    support_phone: initial.support_phone ?? "",
    announcement: initial.announcement ?? "",
    pay_on_delivery_enabled: initial.pay_on_delivery_enabled,
    auto_confirm_days: String(initial.auto_confirm_days ?? 7),
  });

  function submit(e: FormEvent) {
    e.preventDefault();
    action.mutate({
      path: "/settings",
      body: {
        commission_rate: Number(form.commission_rate),
        support_email: form.support_email || null,
        support_phone: form.support_phone || null,
        announcement: form.announcement || null,
        pay_on_delivery_enabled: form.pay_on_delivery_enabled,
        auto_confirm_days: Number(form.auto_confirm_days || 7),
      },
      success: "Settings saved",
    });
  }

  return (
    <form onSubmit={submit} className="grid gap-4 p-4 md:grid-cols-2">
      <Input
        label="Commission (%)"
        inputMode="decimal"
        value={form.commission_rate}
        onChange={(e) => setForm({ ...form, commission_rate: e.target.value.replace(/[^\d.]/g, "") })}
        hint="Taken from the item total of every new order (0 to 50%). Existing orders keep their rate."
      />
      <div />
      <Input label="Support email" type="email" value={form.support_email} onChange={(e) => setForm({ ...form, support_email: e.target.value })} />
      <Input label="Support phone" value={form.support_phone} onChange={(e) => setForm({ ...form, support_phone: e.target.value })} />
      <div className="md:col-span-2">
        <Input label="Announcement strip" value={form.announcement} onChange={(e) => setForm({ ...form, announcement: e.target.value })} maxLength={160} hint="Short message for the storefront top strip, e.g. “Free delivery in Lagos this weekend”. Leave empty to hide." />
      </div>
      <label className="flex cursor-pointer items-start gap-3 rounded-md border border-border p-3 text-[13px]">
        <input
          type="checkbox"
          className="mt-0.5 h-4 w-4 accent-burgundy"
          checked={form.pay_on_delivery_enabled}
          onChange={(e) => setForm({ ...form, pay_on_delivery_enabled: e.target.checked })}
        />
        <span>
          <span className="block font-semibold">Allow pay on delivery</span>
          <span className="text-muted">Customers can pay on delivery when every seller in their cart offers it.</span>
        </span>
      </label>
      <Input
        label="Auto-confirm delivery after (days)"
        inputMode="numeric"
        value={form.auto_confirm_days}
        onChange={(e) => setForm({ ...form, auto_confirm_days: e.target.value.replace(/\D/g, "") })}
        hint="Shipped packages the customer hasn't confirmed or disputed are marked delivered after this many days (1–60)."
      />
      <div className="md:col-span-2">
        <Button type="submit" loading={action.isPending}>
          Save settings
        </Button>
      </div>
    </form>
  );
}

function ShipmentProviders() {
  const { data, isLoading } = useAdmin<{ data: ShipmentProvider[] }>("/shipment-providers");
  const action = useAdminAction();
  const blank = { name: "", type: "drop_off" as "drop_off" | "courier", address: "", state: "", opening_hours: "", supports_pay_on_delivery: false };
  const [form, setForm] = useState(blank);

  function add(e: FormEvent) {
    e.preventDefault();
    action.mutate(
      { path: "/shipment-providers", method: "POST", body: { ...form, address: form.address || null, state: form.state || null, opening_hours: form.opening_hours || null }, success: "Drop-off centre added" },
      { onSuccess: () => setForm(blank) }
    );
  }

  return (
    <Panel title="Drop-off centres & couriers" bodyClassName="divide-y divide-border">
      {isLoading ? (
        <ListSkeleton rows={2} />
      ) : (
        (data?.data ?? []).map((p) => (
          <div key={p.id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-[13px]">
            <span className="flex items-start gap-2">
              <Building2 size={15} className="mt-0.5 text-burgundy" />
              <span>
                <span className="font-semibold">{p.name}</span> <span className="text-muted">· {p.type === "drop_off" ? "Drop-off centre" : "Courier"}</span>
                <span className="block text-muted">
                  {[p.address, p.state, p.opening_hours].filter(Boolean).join(" · ")}
                  {p.supports_pay_on_delivery ? " · collects cash" : ""}
                </span>
              </span>
            </span>
            <span className="flex items-center gap-2">
              <Button
                size="sm"
                variant="outline"
                onClick={() => action.mutate({ path: `/shipment-providers/${p.id}`, body: { is_active: !p.is_active }, success: p.is_active ? "Hidden from sellers" : "Shown to sellers" })}
              >
                {p.is_active ? "Active" : "Inactive"}
              </Button>
              <button
                type="button"
                aria-label={`Delete ${p.name}`}
                className="text-muted hover:text-crimson"
                onClick={() => action.mutate({ path: `/shipment-providers/${p.id}`, method: "DELETE" })}
              >
                <Trash2 size={15} />
              </button>
            </span>
          </div>
        ))
      )}
      <form onSubmit={add} className="grid gap-3 p-4 md:grid-cols-3">
        <Input label="Name" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} required maxLength={160} />
        <div className="space-y-1.5">
          <label className="block text-[13px] font-medium text-foreground/80" htmlFor="provider-type">
            Type
          </label>
          <select id="provider-type" value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value as "drop_off" | "courier" })} className="h-11 w-full rounded-md border border-border bg-white px-3 text-sm">
            <option value="drop_off">Drop-off centre</option>
            <option value="courier">Courier pickup</option>
          </select>
        </div>
        <Input label="State" value={form.state} onChange={(e) => setForm({ ...form, state: e.target.value })} />
        <Input label="Address" value={form.address} onChange={(e) => setForm({ ...form, address: e.target.value })} />
        <Input label="Opening hours" value={form.opening_hours} onChange={(e) => setForm({ ...form, opening_hours: e.target.value })} />
        <label className="flex items-center gap-2 self-end pb-3 text-[13px]">
          <input type="checkbox" className="h-4 w-4 accent-burgundy" checked={form.supports_pay_on_delivery} onChange={(e) => setForm({ ...form, supports_pay_on_delivery: e.target.checked })} />
          Collects cash on delivery
        </label>
        <div className="md:col-span-3">
          <Button type="submit" loading={action.isPending}>
            Add
          </Button>
        </div>
      </form>
    </Panel>
  );
}

export default function AdminSettingsPage() {
  const { data, isLoading } = useAdmin<{ data: Settings }>("/settings");
  const subs = useAdmin<Page<{ id: number; email: string }>>("/subscribers?per_page=1");

  return (
    <div className="space-y-3">
      <Panel title="Marketplace settings">{isLoading || !data ? <ListSkeleton rows={2} /> : <SettingsForm initial={data.data} />}</Panel>
      <ShipmentProviders />
      <Panel title="Newsletter" bodyClassName="p-4 text-sm">
        <p>
          <strong>{subs.data?.meta.total ?? 0}</strong> active newsletter subscribers (from the footer sign-up), plus customers who opted in at registration.
        </p>
      </Panel>
    </div>
  );
}
