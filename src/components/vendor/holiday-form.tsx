"use client";

import { FormEvent, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { Palmtree } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { toast } from "@/components/ui/toast";
import { api, errorMessage, fieldErrors, type Store, type User } from "@/lib/api";
import { useAuthStore } from "@/store/auth";

const today = () => new Date().toISOString().slice(0, 10);

/** Holiday mode: the store stays visible but nobody can buy until the seller is back. */
export function HolidayForm({ store }: { store: Store }) {
  const client = useQueryClient();
  const setUser = useAuthStore((s) => s.setUser);
  const [form, setForm] = useState({ until: store.holiday_until ?? "", message: store.holiday_message ?? "" });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);
  const active = Boolean(store.holiday_active);

  async function save(on: boolean) {
    setBusy(true);
    setErrors({});
    try {
      const res = await api<{ data: Store }>("/vendor/settings", {
        method: "PUT",
        body: on ? { on_holiday: true, holiday_until: form.until || null, holiday_message: form.message || null } : { on_holiday: false },
      });
      const user = useAuthStore.getState().user;
      if (user) setUser({ ...user, store: res.data } as User);
      void client.invalidateQueries({ queryKey: ["vendor-overview"] });
      toast.success(on ? "Holiday mode is on. Shoppers can't order from you until you're back." : "Welcome back! Your store is open again.");
      if (!on) setForm({ until: "", message: "" });
    } catch (err) {
      setErrors(fieldErrors(err));
      toast.error(errorMessage(err, "Could not update holiday mode."));
    } finally {
      setBusy(false);
    }
  }

  return (
    <form
      onSubmit={(e: FormEvent) => {
        e.preventDefault();
        void save(true);
      }}
      className="grid gap-4 p-4 md:grid-cols-2"
    >
      <div className="flex items-start gap-3 text-[13px] md:col-span-2">
        <Palmtree size={20} className="mt-0.5 shrink-0 text-burgundy" />
        <p className="text-muted">
          Taking a break? Turn on holiday mode: your products stay visible with a &ldquo;seller on holiday&rdquo; notice but can&apos;t be ordered, and they&apos;re left out of search and listings. Orders you already have must still be shipped.
          {active && (
            <span className="mt-1 block font-semibold text-foreground">
              Holiday mode is on{store.holiday_until ? ` until ${new Date(store.holiday_until).toLocaleDateString("en-NG", { day: "numeric", month: "short", year: "numeric" })}` : ""}.
            </span>
          )}
        </p>
      </div>
      <Input label="Back on (optional)" type="date" min={today()} value={form.until} onChange={(e) => setForm({ ...form, until: e.target.value })} error={errors.holiday_until} hint="Your store reopens automatically after this date." />
      <Input label="Message to shoppers (optional)" value={form.message} maxLength={160} onChange={(e) => setForm({ ...form, message: e.target.value })} error={errors.holiday_message} placeholder="e.g. Back after the festive break" />
      <div className="flex flex-wrap gap-2 md:col-span-2">
        <Button type="submit" loading={busy && !active}>
          {active ? "Update holiday" : "Turn on holiday mode"}
        </Button>
        {active && (
          <Button type="button" variant="outline" loading={busy} onClick={() => void save(false)}>
            I&apos;m back: reopen my store
          </Button>
        )}
      </div>
    </form>
  );
}
