"use client";

import { useCallback, useState } from "react";
import { Download } from "lucide-react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Textarea } from "@/components/ui/textarea";
import { Tabs, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { FinanceHeader, FinanceStatus } from "./finance-shared";
import { useAdminQuery } from "./use-admin-query";
import { CampaignPagination } from "./admin-campaign-shared";
import { downloadPaymentReceipt, getPaymentReviews, paymentStatuses, reviewAdvertiserPayment, type AdvertiserPayment } from "@/lib/advertiser-payments";
import { financeLabel } from "@/lib/admin-finance";
import { userDateTime } from "@/lib/admin-users";
import { formatMicros } from "@/lib/advertiser-format";

export function AdminAdvertiserPayments() {
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState("all");
  const [reload, setReload] = useState(0);
  const [selected, setSelected] = useState<AdvertiserPayment | null>(null);
  const [message, setMessage] = useState("");
  const loader = useCallback((signal: AbortSignal) => getPaymentReviews(page, status, signal), [page, status, reload]);
  const { data, error, loading } = useAdminQuery(loader, `${page}:${status}:${reload}`);
  function refreshList() { setReload(v => v + 1); }
  const all = data ? Object.values(data.totals).reduce((sum, item) => ({ count: sum.count + item.count, amount_micros: sum.amount_micros + item.amount_micros }), { count: 0, amount_micros: 0 }) : undefined;
  const total = status === "all" ? all : data?.totals[status as keyof typeof data.totals];

  return <div className="space-y-6">
    <FinanceHeader title="Advertiser payments" description="Verify incoming bank transfers before crediting balances." loading={loading} refresh={refreshList} />
    {message && <p role="status" className="text-sm text-muted-foreground">{message}</p>}
    {error && <p role="alert" className="text-sm text-destructive">{error} <Button variant="outline" size="sm" onClick={refreshList}>Retry</Button></p>}
    <div className="flex flex-wrap items-center justify-between gap-3">
      <Tabs value={status} onValueChange={value => { setStatus(value); setPage(1); }}>
        <TabsList>
          <TabsTrigger value="all">All{all && ` · ${all.count.toLocaleString()}`}</TabsTrigger>
          {paymentStatuses.map(value => <TabsTrigger key={value} value={value}>{value === "pending" ? "Pending review" : financeLabel(value)}{data && ` · ${data.totals[value].count.toLocaleString()}`}</TabsTrigger>)}
        </TabsList>
      </Tabs>
      {total && <p className="text-sm text-muted-foreground">{total.count.toLocaleString()} {total.count === 1 ? "payment" : "payments"} · <span className="font-medium tabular-nums text-foreground">{formatMicros(total.amount_micros)}</span> submitted</p>}
    </div>
    {!data && loading && <p className="text-sm text-muted-foreground">Loading payments…</p>}
    {data && <>
      <div className="overflow-hidden rounded-lg border bg-card" aria-busy={loading}>
        <Table className="min-w-[850px] text-xs [&_th]:text-xs [&_tr>:first-child]:pl-5 [&_tr>:last-child]:pr-5">
          <TableHeader className="bg-muted"><TableRow>
            <TableHead>Payment / Submitted · UTC</TableHead><TableHead>Advertiser</TableHead><TableHead>Bank reference</TableHead>
            <TableHead className="text-right">Submitted · USD</TableHead><TableHead className="text-right">Received · USD</TableHead><TableHead>Status</TableHead><TableHead>Actions</TableHead>
          </TableRow></TableHeader>
          <TableBody>
            {data.data.map(payment => <TableRow key={payment.id}>
              <TableCell className="py-4"><p className="text-sm font-medium">PAY-{payment.id}</p><p className="mt-1 text-muted-foreground">{userDateTime(payment.created_at)}</p></TableCell>
              <TableCell className="max-w-48 whitespace-normal break-words text-sm">{payment.advertiser?.name ?? "Deleted user"}</TableCell>
              <TableCell className="max-w-48 whitespace-normal break-all">{payment.bank_reference}</TableCell>
              <TableCell className="text-right tabular-nums">{formatMicros(payment.submitted_amount_micros)}</TableCell>
              <TableCell className="text-right tabular-nums">{payment.received_amount_micros === null ? "—" : formatMicros(payment.received_amount_micros)}</TableCell>
              <TableCell><FinanceStatus value={payment.status} /></TableCell>
              <TableCell><Button size="sm" variant="outline" onClick={() => { setMessage(""); setSelected(payment); }}>View</Button></TableCell>
            </TableRow>)}
            {!data.data.length && <TableRow><TableCell colSpan={7} className="h-40 text-center text-muted-foreground">No matching payments.</TableCell></TableRow>}
          </TableBody>
        </Table>
      </div>
      <CampaignPagination meta={{ current_page: data.pagination.page, last_page: data.pagination.last_page, total: data.pagination.total }} noun="payments" onPage={setPage} />
      <p className="text-xs text-muted-foreground">USD · UTC</p>
    </>}
    {selected && <PaymentDialog payment={selected} canManage={!!data?.can_manage} onClose={() => setSelected(null)} onSaved={msg => { setSelected(null); setMessage(msg); refreshList(); window.dispatchEvent(new Event("advertiser-payments-updated")); }} />}
  </div>;
}

function PaymentDialog({ payment, canManage, onClose, onSaved }: { payment: AdvertiserPayment; canManage: boolean; onClose: () => void; onSaved: (message: string) => void }) {
  const [action, setAction] = useState<"approved" | "rejected">("approved");
  const [amount, setAmount] = useState((payment.submitted_amount_micros / 1000000).toFixed(2));
  const [note, setNote] = useState("");
  const [showNote, setShowNote] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [downloading, setDownloading] = useState(false);
  const editable = canManage && payment.status === "pending";

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    if (busy || !editable) return;
    setBusy(true); setError("");
    try {
      const response = await reviewAdvertiserPayment(payment.id, { action, ...(action === "approved" ? { received_amount: amount } : {}), note: note.trim() || undefined });
      onSaved(response.message);
    } catch (e) { setError(e instanceof Error ? e.message : "Unable to review payment."); }
    finally { setBusy(false); }
  }

  async function download() {
    setDownloading(true); setError("");
    try { await downloadPaymentReceipt(payment.id); }
    catch (e) { setError(e instanceof Error ? e.message : "Download failed."); }
    finally { setDownloading(false); }
  }

  return <Dialog open onOpenChange={open => { if (!open && !busy) onClose(); }}>
    <DialogContent showCloseButton={!busy} className="max-h-[calc(100dvh-2rem)] overflow-y-auto p-6 sm:max-w-lg">
      <form onSubmit={submit} className="space-y-5">
        <div className="-mx-6 -mt-6 space-y-5 rounded-t-xl border-b bg-muted/45 px-6 pt-6 pb-5">
        <DialogHeader className="pr-7">
          <div className="flex flex-wrap items-center gap-2"><DialogTitle>Payment PAY-{payment.id}</DialogTitle>
            {payment.status === "pending" ? <Badge variant="outline" className="bg-muted text-muted-foreground">Pending review</Badge> : <FinanceStatus value={payment.status} />}
          </div>
          <DialogDescription>{payment.advertiser?.name ?? "Advertiser"} · {userDateTime(payment.created_at)}</DialogDescription>
        </DialogHeader>
        <dl className="grid grid-cols-2 gap-x-5 gap-y-4 text-sm">
          <div><dt className="text-xs text-muted-foreground">Submitted amount · USD</dt><dd className="mt-1 text-xl font-semibold tabular-nums">{formatMicros(payment.submitted_amount_micros)}</dd></div>
          <div><dt className="text-xs text-muted-foreground">Bank reference</dt><dd className="mt-1 break-all font-medium">{payment.bank_reference}</dd></div>
          {payment.received_amount_micros !== null && <div><dt className="text-xs text-muted-foreground">Received · USD</dt><dd className="mt-1 font-medium">{formatMicros(payment.received_amount_micros)}</dd></div>}
        </dl>
        <div className="flex items-center justify-between gap-3 rounded-lg border bg-muted/30 px-3 py-2">
          <span className="text-sm font-medium">Transfer receipt</span>
          <Button type="button" variant="outline" size="sm" disabled={downloading || busy} onClick={download}><Download className="size-3.5" />{downloading ? "Downloading…" : "Download"}</Button>
        </div>
        </div>
        {payment.review_note && <p className="whitespace-pre-wrap text-sm text-muted-foreground">{payment.review_note}</p>}
        {payment.reviewed_at && <p className="text-xs text-muted-foreground">Reviewed by {payment.reviewer_name ?? "Admin"} · {userDateTime(payment.reviewed_at)}</p>}
        {editable && <div className="space-y-4">
          <div><h3 className="font-medium">{action === "approved" ? "Review payment" : "Reject payment"}</h3>
            <p className="mt-1 text-sm text-muted-foreground">{action === "approved" ? "Match the transfer against your bank statement before approving." : "Explain why this transfer could not be verified."}</p></div>
          {action === "approved" && <div className="space-y-2"><Label htmlFor="received-amount">Actual amount received · USD</Label><Input id="received-amount" inputMode="decimal" value={amount} onChange={e => setAmount(e.target.value)} required maxLength={10} disabled={busy}/><p className="text-xs text-muted-foreground">This amount will be credited to the advertiser’s balance.</p></div>}
          {action === "approved" && !showNote && <Button type="button" variant="ghost" size="sm" className="-ml-2" aria-expanded={false} onClick={() => setShowNote(true)}>Add a note</Button>}
          {(action === "rejected" || showNote) && <div className="space-y-2"><Label htmlFor="review-note">{action === "rejected" ? "Reason shown to advertiser" : "Note · Optional"}</Label><Textarea id="review-note" value={note} onChange={e => setNote(e.target.value)} required={action === "rejected"} maxLength={2000} disabled={busy}/></div>}
        </div>}
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
        <DialogFooter className="-mx-6 -mb-6 flex-wrap px-6 py-4">
          <Button type="button" variant="outline" disabled={busy} onClick={onClose}>{editable ? "Cancel" : "Close"}</Button>
          {editable && action === "approved" && <Button type="button" variant="outline" disabled={busy} onClick={() => { setAction("rejected"); setNote(""); setError(""); }}>Reject payment</Button>}
          {editable && action === "rejected" && <Button type="button" variant="outline" disabled={busy} onClick={() => { setAction("approved"); setNote(""); setError(""); }}>Back to approval</Button>}
          {editable && <Button type="submit" variant={action === "rejected" ? "destructive" : "default"} disabled={busy}>{busy ? "Saving…" : action === "approved" ? "Approve & credit" : "Confirm rejection"}</Button>}
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>;
}
