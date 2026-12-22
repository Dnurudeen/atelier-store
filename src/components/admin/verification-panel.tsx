"use client";

import { useEffect, useState } from "react";
import { useQueryClient } from "@tanstack/react-query";
import { AlertTriangle, CheckCircle2, Eye, ExternalLink, Loader2, MinusCircle, ScanSearch, XCircle } from "lucide-react";
import { Panel } from "@/components/layout/dashboard-shell";
import { Button } from "@/components/ui/button";
import { StatusBadge } from "@/components/ui/status-badge";
import { toast } from "@/components/ui/toast";
import { api, apiBlobUrl, errorMessage, type SellerVerification, type VerificationCheck, type VerificationReport } from "@/lib/api";
import { formatDate } from "@/lib/account";
import { CHECK_ORDER, readIdText, VERDICT_COPY } from "@/lib/verification";
import { cn } from "@/lib/utils";

const ICON = {
  pass: { icon: CheckCircle2, tone: "text-emerald-600" },
  warn: { icon: AlertTriangle, tone: "text-amber-600" },
  fail: { icon: XCircle, tone: "text-crimson" },
  skipped: { icon: MinusCircle, tone: "text-muted" },
} as const;

function useDocument(path: string | null) {
  const [url, setUrl] = useState<string | null>(null);
  const [error, setError] = useState("");
  useEffect(() => {
    if (!path) return;
    let created: string | null = null;
    apiBlobUrl(path)
      .then((u) => {
        created = u;
        setUrl(u);
      })
      .catch((err) => setError(errorMessage(err, "Could not load the document.")));
    return () => {
      if (created) URL.revokeObjectURL(created);
    };
  }, [path]);
  return { url, error };
}

function DocumentImage({ title, url, error }: { title: string; url: string | null; error: string }) {
  return (
    <figure className="space-y-1">
      <figcaption className="text-[12px] font-semibold text-muted uppercase">{title}</figcaption>
      <div className="flex h-56 items-center justify-center overflow-hidden rounded-md border border-border bg-surface">
        {url ? (
          <a href={url} target="_blank" rel="noreferrer" className="h-full w-full">
            {/* eslint-disable-next-line @next/next/no-img-element -- private blob URL */}
            <img src={url} alt={title} className="h-full w-full object-contain" />
          </a>
        ) : error ? (
          <span className="text-[13px] text-crimson">{error}</span>
        ) : (
          <Loader2 className="animate-spin text-muted" size={20} />
        )}
      </div>
    </figure>
  );
}

function CheckRow({ check }: { check: VerificationCheck }) {
  const { icon: Icon, tone } = ICON[check.status];
  return (
    <li className="flex gap-3 px-4 py-3 text-[13px]">
      <Icon size={18} className={cn("mt-0.5 shrink-0", tone)} />
      <div className="min-w-0 flex-1 space-y-1">
        <p className="font-semibold">{check.label}</p>
        <p className="text-muted">{check.detail}</p>
        {check.account_name && (
          <p>
            Name on the bank account: <span className="font-semibold">{check.account_name}</span>
            {check.score !== undefined && <span className="text-muted"> · match {Math.round(check.score * 100)}%</span>}
          </p>
        )}
        {check.numbers_found && check.numbers_found.length > 0 && <p>Numbers read on the ID: {check.numbers_found.join(", ")}</p>}
        {check.record && (
          <div className="flex gap-3 rounded-md bg-surface p-2">
            {check.record.photo && (
              // eslint-disable-next-line @next/next/no-img-element -- base64 portrait from the identity service
              <img src={check.record.photo} alt="Official photo" className="h-20 w-16 rounded object-cover" />
            )}
            <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5">
              <dt className="text-muted">Name</dt>
              <dd className="font-semibold">{check.record.full_name}</dd>
              {check.record.date_of_birth && (
                <>
                  <dt className="text-muted">Date of birth</dt>
                  <dd>{check.record.date_of_birth}</dd>
                </>
              )}
              {check.record.phone && (
                <>
                  <dt className="text-muted">Phone</dt>
                  <dd>{check.record.phone}</dd>
                </>
              )}
            </dl>
          </div>
        )}
        {check.search_url && (
          <a href={check.search_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 font-semibold text-burgundy hover:underline">
            Open CAC public search <ExternalLink size={12} />
          </a>
        )}
      </div>
    </li>
  );
}

/**
 * Admin review of a seller's identity documents, with one-click "Verify":
 * reads the ID photo with OCR in this browser, then runs the free server checks
 * (bank account name via Paystack, duplicates, formats) and the paid lookup if enabled.
 */
export function VerificationPanel({ storeId, verification }: { storeId: number; verification: SellerVerification | null | undefined }) {
  const client = useQueryClient();
  const idDoc = useDocument(verification ? `/admin/vendors/${storeId}/verification/id` : null);
  const cacDoc = useDocument(verification?.has_cac_document ? `/admin/vendors/${storeId}/verification/cac` : null);
  const [report, setReport] = useState<VerificationReport | null>(verification?.verification_report ?? null);
  const [ocrText, setOcrText] = useState("");
  const [step, setStep] = useState<string | null>(null);
  const [revealed, setRevealed] = useState<{ nin: string | null; bvn: string | null } | null>(null);

  if (!verification) {
    return (
      <Panel title="Verification documents" bodyClassName="p-4 text-[13px] text-muted">
        The seller hasn&apos;t submitted documents yet. A new store can only be approved after they do.
      </Panel>
    );
  }

  async function verify() {
    let text = "";
    try {
      if (idDoc.url) {
        setStep("Reading the ID photo… 0%");
        text = await readIdText(idDoc.url, (pct) => setStep(`Reading the ID photo… ${pct}%`));
        setOcrText(text);
      }
    } catch {
      toast.error("Couldn't read the ID photo automatically. The other checks still run.");
    }
    try {
      setStep("Checking the bank account and records…");
      const res = await api<{ data: VerificationReport }>(`/admin/vendors/${storeId}/verify`, { method: "POST", body: { ocr_text: text.slice(0, 20000) || null } });
      setReport(res.data);
      void client.invalidateQueries({ queryKey: ["admin"] });
    } catch (err) {
      toast.error(errorMessage(err, "Verification failed."));
    } finally {
      setStep(null);
    }
  }

  async function reveal() {
    try {
      const res = await api<{ data: { nin: string | null; bvn: string | null } }>(`/admin/vendors/${storeId}/verification/reveal`, { method: "POST" });
      setRevealed(res.data);
    } catch (err) {
      toast.error(errorMessage(err));
    }
  }

  const checks = report ? CHECK_ORDER.map((k) => report.checks[k]).filter(Boolean) : [];

  return (
    <Panel
      title={
        <span className="flex flex-wrap items-center gap-2">
          Verification documents <StatusBadge status={verification.status === "submitted" ? "requested" : verification.status} label={verification.status === "submitted" ? "Awaiting review" : undefined} />
        </span>
      }
      action={
        <Button size="sm" onClick={() => void verify()} loading={Boolean(step)}>
          <ScanSearch size={15} /> Verify
        </Button>
      }
      bodyClassName="space-y-4 p-4"
    >
      <div className="grid gap-4 text-[13px] md:grid-cols-3">
        <dl className="space-y-1">
          {(["nin", "bvn"] as const).map((k) =>
            verification[`${k}_masked`] ? (
              <div key={k} className="flex justify-between gap-2">
                <dt className="text-muted uppercase">{k}</dt>
                <dd className="font-mono font-semibold">{revealed?.[k] ?? verification[`${k}_masked`]}</dd>
              </div>
            ) : null
          )}
          <div className="flex justify-between gap-2">
            <dt className="text-muted">ID type</dt>
            <dd>{verification.id_document_label}</dd>
          </div>
          {verification.cac_number && (
            <div className="flex justify-between gap-2">
              <dt className="text-muted">CAC</dt>
              <dd className="font-mono">{verification.cac_number}</dd>
            </div>
          )}
          <div className="flex justify-between gap-2">
            <dt className="text-muted">Submitted</dt>
            <dd>{formatDate(verification.submitted_at, true)}</dd>
          </div>
          {!revealed && (
            <button type="button" onClick={() => void reveal()} className="mt-1 inline-flex items-center gap-1 text-[12px] font-semibold text-burgundy hover:underline">
              <Eye size={13} /> Show full numbers (logged)
            </button>
          )}
          {verification.rejection_reason && <p className="text-crimson">Last rejection: {verification.rejection_reason}</p>}
        </dl>
        <DocumentImage title="Government ID" url={idDoc.url} error={idDoc.error} />
        {verification.has_cac_document ? <DocumentImage title="CAC certificate" url={cacDoc.url} error={cacDoc.error} /> : <p className="self-center text-muted">No CAC certificate (optional).</p>}
      </div>

      {step && (
        <p className="flex items-center gap-2 rounded-md bg-surface px-3 py-2 text-[13px]">
          <Loader2 size={15} className="animate-spin" /> {step}
        </p>
      )}

      {report && !step && (
        <div className="rounded-md border border-border">
          <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-4 py-2.5">
            <span className={cn("rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset", VERDICT_COPY[report.verdict].tone)}>{VERDICT_COPY[report.verdict].label}</span>
            <span className="text-[12px] text-muted">
              Checked {formatDate(report.ran_at, true)} by {report.ran_by}
            </span>
          </div>
          <ul className="divide-y divide-border">
            {checks.map((c) => (
              <CheckRow key={c.key} check={c} />
            ))}
          </ul>
          {ocrText && (
            <details className="border-t border-border px-4 py-2.5 text-[13px]">
              <summary className="cursor-pointer font-semibold">Text read from the ID photo</summary>
              <pre className="mt-2 max-h-48 overflow-auto rounded bg-surface p-2 text-[12px] whitespace-pre-wrap">{ocrText}</pre>
            </details>
          )}
          <p className="border-t border-border px-4 py-2 text-[12px] text-muted">
            These checks help you decide; they don&apos;t approve anything. Compare the photo with the seller&apos;s details, then approve or reject the store above.
          </p>
        </div>
      )}
    </Panel>
  );
}
