"use client";

import { FormEvent, useEffect, useRef, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { BadgeCheck, Clock, FileImage, Loader2, ShieldAlert, Upload } from "lucide-react";
import { Button } from "@/components/ui/button";
import { ListSkeleton } from "@/components/ui/empty-state";
import { uploadImageFile } from "@/components/ui/image-uploader";
import { Input } from "@/components/ui/input";
import { toast } from "@/components/ui/toast";
import { api, apiBlobUrl, errorMessage, fieldErrors, type SellerVerification } from "@/lib/api";
import { formatDate } from "@/lib/account";
import { ID_TYPES, isCacNumber, isElevenDigits } from "@/lib/verification";
import { useVendorQuery } from "@/lib/vendor";
import { cn } from "@/lib/utils";

/** Picks an image, uploads it to the private documents store and shows a local preview. */
function PrivateDocument({ label, hint, path, previewPath, onUploaded, error }: { label: string; hint: string; path: string; previewPath?: string; onUploaded: (path: string) => void; error?: string }) {
  const input = useRef<HTMLInputElement>(null);
  const [busy, setBusy] = useState(false);
  const [preview, setPreview] = useState<string | null>(null);
  const [failed, setFailed] = useState("");

  // Show the already-submitted document (fetched with the seller's token).
  useEffect(() => {
    if (!previewPath || preview) return;
    let url: string | null = null;
    apiBlobUrl(previewPath)
      .then((u) => {
        url = u;
        setPreview(u);
      })
      .catch(() => undefined);
    return () => {
      if (url) URL.revokeObjectURL(url);
    };
  }, [previewPath, preview]);

  async function pick(file: File | undefined) {
    if (!file) return;
    setFailed("");
    setBusy(true);
    try {
      const res = await uploadImageFile(file, "verification");
      setPreview(URL.createObjectURL(file));
      onUploaded(res.path);
    } catch (err) {
      setFailed(errorMessage(err, "Upload failed."));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div>
      <p className="mb-1.5 text-[13px] font-medium text-foreground/80">{label}</p>
      <button
        type="button"
        onClick={() => input.current?.click()}
        className={cn("flex h-36 w-full items-center justify-center overflow-hidden rounded-md border border-dashed bg-surface text-[13px] text-muted hover:border-burgundy", (error || failed) && "border-crimson")}
      >
        {busy ? (
          <Loader2 className="animate-spin" size={20} />
        ) : preview ? (
          // eslint-disable-next-line @next/next/no-img-element -- local/blob preview of a private document
          <img src={preview} alt={label} className="h-full w-full object-contain" />
        ) : (
          <span className="flex flex-col items-center gap-1">
            <Upload size={18} /> Upload photo
          </span>
        )}
      </button>
      <input ref={input} type="file" accept="image/jpeg,image/png,image/webp" className="hidden" onChange={(e) => void pick(e.target.files?.[0])} />
      <p className={cn("mt-1 text-xs", error || failed ? "text-crimson" : "text-muted")}>{error || failed || (path ? "Uploaded. Tap to replace." : hint)}</p>
    </div>
  );
}

const STATUS = {
  submitted: { icon: Clock, text: "Under review", tone: "bg-amber-50 text-amber-900" },
  approved: { icon: BadgeCheck, text: "Verified", tone: "bg-emerald-50 text-emerald-900" },
  rejected: { icon: ShieldAlert, text: "Needs attention", tone: "bg-rose-50 text-rose-900" },
} as const;

export function VerificationForm() {
  const client = useQueryClient();
  const { data, isLoading } = useVendorQuery<{ data: SellerVerification | null; store_status: string }>("vendor-verification", "/vendor/verification");
  const [editing, setEditing] = useState(false);
  const [form, setForm] = useState({ nin: "", bvn: "", id_document_type: "nin_slip" as SellerVerification["id_document_type"], id_document_path: "", cac_number: "", cac_document_path: "" });
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState(false);

  if (isLoading) return <ListSkeleton rows={2} />;
  const v = data?.data ?? null;
  const showForm = !v || v.status === "rejected" || (editing && v.status !== "approved");

  async function submit(e: FormEvent) {
    e.preventDefault();
    const next: Record<string, string> = {};
    if (!form.nin && !form.bvn) next.nin = "Enter your NIN or your BVN.";
    if (form.nin && !isElevenDigits(form.nin)) next.nin = "A NIN has 11 digits.";
    if (form.bvn && !isElevenDigits(form.bvn)) next.bvn = "A BVN has 11 digits.";
    if (!form.id_document_path) next.id_document_path = "Upload a photo of your ID.";
    if (form.cac_number && !isCacNumber(form.cac_number)) next.cac_number = "Enter the CAC number as shown on your certificate, e.g. RC1234567.";
    setErrors(next);
    if (Object.keys(next).length) return;

    setBusy(true);
    try {
      const res = await api<{ message: string }>("/vendor/verification", {
        method: "POST",
        body: {
          nin: form.nin || null,
          bvn: form.bvn || null,
          id_document_type: form.id_document_type,
          id_document_path: form.id_document_path,
          cac_number: form.cac_number || null,
          cac_document_path: form.cac_document_path || null,
        },
      });
      toast.success(res.message);
      setEditing(false);
      setForm({ ...form, nin: "", bvn: "" });
      void client.invalidateQueries({ queryKey: ["vendor-verification"] });
      void client.invalidateQueries({ queryKey: ["vendor-overview"] });
    } catch (err) {
      setErrors(fieldErrors(err));
      toast.error(errorMessage(err, "Could not submit your documents."));
    } finally {
      setBusy(false);
    }
  }

  return (
    <div className="space-y-4 p-4" id="verification">
      {v && (
        <div className="flex flex-wrap items-start justify-between gap-3 rounded-md bg-surface p-3 text-[13px]">
          <div className="space-y-0.5">
            <p className={cn("inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold", STATUS[v.status].tone)}>
              {(() => {
                const Icon = STATUS[v.status].icon;
                return <Icon size={13} />;
              })()}
              {STATUS[v.status].text}
            </p>
            <p>
              {v.nin_masked && <>NIN {v.nin_masked} · </>}
              {v.bvn_masked && <>BVN {v.bvn_masked} · </>}
              <FileImage size={13} className="inline" /> {v.id_document_label}
              {v.cac_number && <> · CAC {v.cac_number}</>}
            </p>
            <p className="text-muted">Submitted {formatDate(v.submitted_at, true)}</p>
            {v.status === "rejected" && v.rejection_reason && <p className="font-semibold text-crimson">Reason: {v.rejection_reason}</p>}
          </div>
          {v.status === "submitted" && !editing && (
            <Button size="sm" variant="outline" onClick={() => setEditing(true)}>
              Update documents
            </Button>
          )}
        </div>
      )}

      {showForm && (
        <form onSubmit={submit} noValidate className="grid gap-4 md:grid-cols-2">
          <p className="text-[13px] text-muted md:col-span-2">
            We verify every seller to keep buyers safe. Enter your NIN or BVN (at least one) and upload a clear photo of a government ID. Your numbers are encrypted and only Atelier&apos;s verification team can see them.
          </p>
          <Input label="NIN (National Identification Number)" inputMode="numeric" maxLength={11} value={form.nin} onChange={(e) => setForm({ ...form, nin: e.target.value.replace(/\D/g, "") })} error={errors.nin} placeholder="11 digits" />
          <Input label="BVN (Bank Verification Number)" inputMode="numeric" maxLength={11} value={form.bvn} onChange={(e) => setForm({ ...form, bvn: e.target.value.replace(/\D/g, "") })} error={errors.bvn} placeholder="11 digits" />
          <div className="space-y-1.5">
            <label className="block text-[13px] font-medium text-foreground/80" htmlFor="id-type">
              ID document type
            </label>
            <select id="id-type" value={form.id_document_type} onChange={(e) => setForm({ ...form, id_document_type: e.target.value as SellerVerification["id_document_type"] })} className="h-11 w-full rounded-md border border-border bg-white px-3 text-sm">
              {ID_TYPES.map((t) => (
                <option key={t.value} value={t.value}>
                  {t.label}
                </option>
              ))}
            </select>
          </div>
          <PrivateDocument
            label="Photo of your ID"
            hint="Clear, well-lit photo showing your name and number."
            path={form.id_document_path}
            previewPath={v && !form.id_document_path ? "/vendor/verification/file/id" : undefined}
            onUploaded={(path) => setForm((f) => ({ ...f, id_document_path: path }))}
            error={errors.id_document_path}
          />
          <Input label="CAC registration number (optional)" value={form.cac_number} onChange={(e) => setForm({ ...form, cac_number: e.target.value })} error={errors.cac_number} placeholder="RC1234567 or BN1234567" />
          <PrivateDocument
            label="CAC certificate (optional)"
            hint="Only if your business is registered."
            path={form.cac_document_path}
            onUploaded={(path) => setForm((f) => ({ ...f, cac_document_path: path }))}
          />
          <div className="flex gap-2 md:col-span-2">
            <Button type="submit" loading={busy}>
              Submit for verification
            </Button>
            {editing && (
              <Button type="button" variant="outline" onClick={() => setEditing(false)}>
                Cancel
              </Button>
            )}
          </div>
        </form>
      )}
    </div>
  );
}
