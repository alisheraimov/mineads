"use client";

import { useEffect, useRef, useState } from "react";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Badge } from "@/components/ui/badge";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { formatMicros } from "@/lib/advertiser-format";
import { ApiError } from "@/lib/auth";
import { getAdvertiserPayments, submitAdvertiserPayment, type AdvertiserPayment, type PaymentHistory } from "@/lib/advertiser-payments";

export function PaymentFunding({ suspended, onApprovedRefresh }: { suspended: boolean; onApprovedRefresh: () => void }) {
  const [history, setHistory] = useState<PaymentHistory | null>(null);
  const [page, setPage] = useState(1);
  const [reload, setReload] = useState(0);
  const [open, setOpen] = useState(false);
  const [resubmission, setResubmission] = useState<AdvertiserPayment | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [fields, setFields] = useState<Record<string, string[]>>({});
  const returnFocus = useRef<HTMLButtonElement | null>(null);

  function openPayment(payment: AdvertiserPayment | null, trigger: HTMLButtonElement) {
    returnFocus.current = trigger;
    setResubmission(payment); setOpen(true); setError(""); setFields({}); setMessage("");
  }

  function closePayment() {
    if (busy) return;
    setOpen(false); setError(""); setFields({});
  }
  useEffect(() => {
    const controller = new AbortController();
    getAdvertiserPayments(page, controller.signal).then(setHistory).catch((e) => {
      if (!controller.signal.aborted) setError(e instanceof Error ? e.message : "Unable to load payments.");
    });
    return () => controller.abort();
  }, [page, reload]);

  async function submit(event: React.FormEvent<HTMLFormElement>) {
    event.preventDefault();
    if (busy) return;
    const body = new FormData(event.currentTarget);
    setBusy(true); setError(""); setFields({}); setMessage("");
    try {
      const result = await submitAdvertiserPayment(body);
      setMessage(result.message); setOpen(false); setPage(1); setReload(v => v + 1); onApprovedRefresh();
    } catch (e) {
      setError(e instanceof Error ? e.message : "Unable to submit payment.");
      if (e instanceof ApiError) setFields(e.errors);
    } finally { setBusy(false); }
  }

  const bank = history?.bank.details;
  return <section id="funding" className="scroll-mt-6 space-y-4 border-t pt-6">
    <div className="flex flex-wrap items-center justify-between gap-3">
      <div><h2 className="text-base font-medium">Funding</h2><p className="mt-1 text-sm text-muted-foreground">Add USD funds by bank transfer.</p></div>
      {bank && !suspended && <Button onClick={event => openPayment(null, event.currentTarget)}>Submit payment</Button>}
    </div>
    {error && !open && <div role="alert" className="text-sm text-destructive">{error} {!history && <Button variant="outline" size="sm" onClick={() => { setError(""); setReload(v => v + 1); }}>Retry</Button>}</div>}
    {message && <p role="status" className="text-sm text-emerald-700 dark:text-emerald-400">{message}</p>}
    {!history && !error && <p className="text-sm text-muted-foreground">Loading payment instructions…</p>}
    {history && !bank && <p className="text-sm text-muted-foreground">Bank transfers are not available yet.</p>}
    {suspended && <p className="text-sm text-muted-foreground">Funding is unavailable while your account is suspended.</p>}
    {bank && history && !suspended && <div className="space-y-3 rounded-lg border bg-card p-4">
      <h3 className="font-medium">Bank transfer instructions · USD</h3>
      <dl className="grid gap-3 text-sm sm:grid-cols-2">
        {[["Beneficiary", bank.beneficiary], ["Bank", bank.bank_name], ["Account / IBAN", bank.account], ["SWIFT / BIC", bank.swift], ["Bank address", bank.address], ["Payment reference", history.payment_reference]].filter(([, value]) => value).map(([label, value]) =>
          <div key={label}><dt className="text-xs text-muted-foreground">{label}</dt><dd className="mt-1 break-all font-medium">{value}</dd></div>)}
      </dl>
      {bank.instructions && <p className="whitespace-pre-wrap text-sm text-muted-foreground">{bank.instructions}</p>}
      <p className="text-xs text-muted-foreground">Include the payment reference in the transfer. After transferring, submit your receipt for review.</p>
    </div>}
    <Dialog open={open} onOpenChange={value => { if (!value) closePayment(); }}>
      <DialogContent showCloseButton={!busy} className="sm:max-w-md" onCloseAutoFocus={event => {
        event.preventDefault();
        returnFocus.current?.focus();
      }}>
        <DialogHeader>
          <DialogTitle>{resubmission ? "Resubmit bank transfer" : "Submit a bank transfer"}</DialogTitle>
          <DialogDescription>Enter your transfer details and attach the receipt for review.</DialogDescription>
        </DialogHeader>
        <form onSubmit={submit} className="space-y-4">
      {resubmission && <input type="hidden" name="resubmit_id" value={resubmission.id}/>}
      <div className="space-y-2"><Label htmlFor="transfer-amount">Amount sent · USD</Label><Input id="transfer-amount" name="amount" inputMode="decimal" placeholder="100.00" defaultValue={resubmission ? (resubmission.submitted_amount_micros / 1000000).toFixed(2) : ""} required maxLength={10} disabled={busy}/>{fields.amount && <p className="text-xs text-destructive">{fields.amount[0]}</p>}</div>
      <div className="space-y-2"><Label htmlFor="bank-reference">Bank transaction reference</Label><Input id="bank-reference" name="bank_reference" defaultValue={resubmission?.bank_reference ?? ""} required maxLength={150} disabled={busy}/>{fields.bank_reference && <p className="text-xs text-destructive">{fields.bank_reference[0]}</p>}</div>
      <div className="space-y-2"><Label htmlFor="transfer-receipt">Transfer receipt</Label><Input id="transfer-receipt" name="receipt" type="file" accept=".pdf,.png,.jpg,.jpeg" required disabled={busy}/><p className="text-xs text-muted-foreground">PDF, PNG or JPG, up to 5 MB.</p>{fields.receipt && <p className="text-xs text-destructive">{fields.receipt[0]}</p>}</div>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      <DialogFooter><Button type="button" variant="outline" disabled={busy} onClick={closePayment}>Cancel</Button><Button type="submit" disabled={busy}>{busy ? "Submitting…" : "Submit for review"}</Button></DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
    {history && history.data.length > 0 && <div className="space-y-3"><h3 className="font-medium">Payment submissions</h3>
      {history.data.map(payment => <div key={payment.id} className="flex flex-wrap items-start justify-between gap-2 rounded-lg border p-3 text-sm">
        <div><p className="font-medium">{formatMicros(payment.received_amount_micros ?? payment.submitted_amount_micros)} USD</p><p className="break-all text-xs text-muted-foreground">{payment.bank_reference} · {new Date(payment.created_at).toLocaleDateString()}</p>{payment.review_note && <p className="mt-1">{payment.review_note}</p>}</div>
        <Badge variant="outline">{payment.status === "pending" ? "Pending review" : payment.status === "approved" ? "Approved" : "Rejected"}</Badge>
        {payment.status === "rejected" && bank && !suspended && <Button size="sm" variant="outline" onClick={event => openPayment(payment, event.currentTarget)}>Resubmit</Button>}
      </div>)}
      {history.pagination.last_page > 1 && <div className="flex items-center gap-3"><Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage(v => v - 1)}>Previous</Button><span className="text-xs">{page} / {history.pagination.last_page}</span><Button variant="outline" size="sm" disabled={page >= history.pagination.last_page} onClick={() => setPage(v => v + 1)}>Next</Button></div>}
    </div>}
  </section>;
}
