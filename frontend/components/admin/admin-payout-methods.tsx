"use client";

import { useCallback, useState } from "react";
import { Button } from "@/components/ui/button";
import { Tabs, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { FinanceHeader, FinanceStatus } from "./finance-shared";
import { useAdminQuery } from "./use-admin-query";
import { countryName, getAdminMethodDetails, getMethodReviews, methodLabels, type MethodDetails, type PayoutMethod } from "@/lib/publisher-payout-methods";

export function DestinationDetails({ details }: { details: MethodDetails }) {
  const labels: Record<string, string> = { bank_name: "Bank", account_number: "Account / IBAN", routing_number: "Routing number", account_type: "Account type", swift_bic: "SWIFT / BIC", address: "Address", email: "Wise email", phone: "Phone", last_four: "Card ending", collection_reference: "Secure collection reference" };
  return <dl className="grid gap-3 text-sm sm:grid-cols-2">{Object.entries(details).filter(([key, value]) => labels[key] && value).map(([key, value]) =>
    <div key={key}><dt className="text-xs text-muted-foreground">{labels[key]}</dt><dd className="mt-1 break-all font-medium">{value}</dd></div>)}</dl>;
}

export function AdminPayoutMethods() {
  const [status, setStatus] = useState("all"), [page, setPage] = useState(1);
  const [selected, setSelected] = useState<PayoutMethod | null>(null);
  const loader = useCallback((signal: AbortSignal) => getMethodReviews(page, status, signal), [page, status]);
  const { data, error, loading, refresh } = useAdminQuery(loader, `${page}:${status}`);
  return <div className="space-y-6">
    <FinanceHeader title="Payout methods" description="Inspect saved publisher payout destinations." loading={loading} refresh={refresh} />
    <Tabs value={status} onValueChange={v => { setStatus(v); setPage(1); }}><TabsList>{[["all", "All"], ["active", "Active"], ["invalid", "Invalid"]].map(([value, label]) => <TabsTrigger key={value} value={value}>{label}</TabsTrigger>)}</TabsList></Tabs>
    {error && <p role="alert" className="text-sm text-destructive">{error} <Button variant="outline" size="sm" onClick={refresh}>Retry</Button></p>}
    {!data && loading && <p className="text-sm text-muted-foreground">Loading payout methods…</p>}
    {data && <><div className="overflow-hidden rounded-lg border bg-card"><Table className="min-w-[700px] text-xs [&_tr>:first-child]:pl-5 [&_tr>:last-child]:pr-5">
      <TableHeader className="bg-muted"><TableRow><TableHead>Publisher</TableHead><TableHead>Method</TableHead><TableHead>Country</TableHead><TableHead>Destination</TableHead><TableHead>Status</TableHead><TableHead>Actions</TableHead></TableRow></TableHeader>
      <TableBody>{data.data.map(m => <TableRow key={m.id}><TableCell className="py-4 font-medium">{m.publisher_name}</TableCell><TableCell>{methodLabels[m.method]}</TableCell><TableCell>{countryName(m.country_code)}</TableCell><TableCell>{m.display_hint}</TableCell><TableCell><FinanceStatus value={m.status} /></TableCell><TableCell><Button size="sm" variant="outline" onClick={() => setSelected(m)}>View</Button></TableCell></TableRow>)}
        {!data.data.length && <TableRow><TableCell colSpan={6} className="h-36 text-center text-muted-foreground">No matching payout methods.</TableCell></TableRow>}
      </TableBody></Table></div>
      <div className="flex items-center justify-between text-sm text-muted-foreground"><span>{data.pagination.total} methods</span><div className="flex items-center gap-2"><Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage(v => v - 1)}>Previous</Button><span>{page} / {data.pagination.last_page}</span><Button variant="outline" size="sm" disabled={page >= data.pagination.last_page} onClick={() => setPage(v => v + 1)}>Next</Button></div></div>
    </>}
    {selected && <MethodDetailsDialog method={selected} canReveal={!!data?.can_manage} onClose={() => setSelected(null)} />}
  </div>;
}

function MethodDetailsDialog({ method, canReveal, onClose }: { method: PayoutMethod; canReveal: boolean; onClose: () => void }) {
  const [details, setDetails] = useState<MethodDetails | null>(null);
  const [busy, setBusy] = useState(false), [error, setError] = useState("");
  async function reveal() {
    setBusy(true); setError("");
    try { setDetails((await getAdminMethodDetails(method.id)).details); }
    catch (e) { setError(e instanceof Error ? e.message : "Unable to load details."); }
    finally { setBusy(false); }
  }
  return <Dialog open onOpenChange={v => { if (!v) onClose(); }}><DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-lg">
    <DialogHeader><DialogTitle>{methodLabels[method.method]} payout method</DialogTitle><DialogDescription>{method.publisher_name} · {countryName(method.country_code)}</DialogDescription></DialogHeader>
    <div className="flex items-center justify-between"><span className="text-sm font-medium">{method.beneficiary_name}</span><FinanceStatus value={method.status} /></div>
    <p className="text-sm text-muted-foreground">{method.display_hint}</p>
    {canReveal && (details ? <DestinationDetails details={details} /> : <Button variant="outline" disabled={busy} onClick={reveal}>Reveal destination</Button>)}
    {method.review_note && <p className="text-sm text-muted-foreground">{method.review_note}</p>}
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    <DialogFooter><Button variant="outline" onClick={onClose}>Close</Button></DialogFooter>
  </DialogContent></Dialog>;
}
