"use client";
import { SummaryCard } from "@/components/ui/summary-card";


import { useCallback, useState } from "react";
import Link from "next/link";
import { useRouter } from "@/lib/navigation";
import { ArrowLeft, ChevronRight, ChevronsUpDown, Check, Download, RefreshCw } from "lucide-react";
import { Button } from "@/components/ui/button";
import { Badge } from "@/components/ui/badge";
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover";
import { Command, CommandInput, CommandList, CommandGroup, CommandItem, CommandEmpty } from "@/components/ui/command";
import { exportFinance, getFinanceOptions, financeLabel, type FinanceIdentity } from "@/lib/admin-finance";
import { ApiError, clearToken } from "@/lib/auth";
import { useAdminQuery } from "./use-admin-query";

export function FinanceHeader({ title, description, loading, refresh, detail = false }: { title: string; description: string; loading: boolean; refresh: () => void; detail?: boolean }) {
 return <><nav aria-label="Breadcrumb" className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground"><span>Admin</span><ChevronRight className="size-3.5" /><Link href="/admin/finance">Finance</Link>{title !== "Finance overview" && <><ChevronRight className="size-3.5" />{detail && <><Link href="/admin/finance/payouts">Payouts</Link><ChevronRight className="size-3.5" /></>}<span className="text-foreground" aria-current="page">{title}</span></>}</nav><div className="flex flex-wrap items-center justify-between gap-4"><div><h1 className="text-2xl font-semibold">{title}</h1><p className="mt-2 text-sm text-muted-foreground">{description}</p></div><div className="flex flex-wrap items-center gap-2"><Button variant="outline" size="sm" disabled={loading} onClick={refresh}><RefreshCw className={loading ? "animate-spin" : ""} />Refresh</Button>{detail && <Button asChild size="sm" variant="outline"><Link href="/admin/finance/payouts"><ArrowLeft aria-hidden="true" />Back to payouts</Link></Button>}</div></div></>;
}
export function FinanceStatus({ value }: { value: string }) { return <Badge variant="outline" className={value === "paid" || value === "payable" || value === "approved" ? "border-emerald-500/20 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400" : value === "failed" || value === "held" || value === "rejected" ? "border-rose-500/20 bg-rose-500/10 text-rose-700 dark:text-rose-400" : value === "pending" || value === "pending_earning" ? "border-amber-500/20 bg-amber-500/10 text-amber-700 dark:text-amber-400" : "bg-muted text-muted-foreground"}>{value === "held" ? "Held · Suspended server" : financeLabel(value)}</Badge>; }
export function FinanceIdentityLink({ data, canLink }: { data: FinanceIdentity | null; canLink: boolean }) { return data ? <div>{canLink ? <Link href={"/admin/users/" + data.id} className="text-sm hover:underline">{data.name}</Link> : <span className="text-sm">{data.name}</span>}<p className="mt-1 text-xs text-muted-foreground">U-{data.id}{data.deleted ? " · Deleted" : ""}</p></div> : <span className="text-muted-foreground">Unavailable account</span>; }
export function FinanceMetric({ label, value, help, href, caption }: { label: string; value: string; help: string; href?: string; caption?: string }) {
 return <SummaryCard label={label} value={value} help={help} href={href} caption={caption} />;
}
export function FinanceExport({ path, query }: { path: string; query: string }) {
 const [busy, setBusy] = useState(false), [error, setError] = useState(""); const router = useRouter();
 return <div className="space-y-2"><Button size="sm" variant="outline" disabled={busy} onClick={async () => { setBusy(true); setError(""); try { await exportFinance(path, query); } catch (e) { if (e instanceof ApiError && e.status === 401) { clearToken(); router.replace("/login"); } setError(e instanceof Error ? e.message : "Export failed. Try again."); } finally { setBusy(false); } }}><Download />{busy ? "Exporting…" : error ? "Retry export" : "Export CSV"}</Button>{error && <p role="alert" className="max-w-sm text-xs text-destructive">{error}</p>}</div>;
}
export function FinanceAccountFilter({ kind, value, onChange, onRelated }: { kind: "advertiser" | "publisher"; value: string; onChange: (v: string) => void; onRelated?: (v: string) => void }) {
 const [open, setOpen] = useState(false), [search, setSearch] = useState("");
 const loader = useCallback((signal: AbortSignal) => getFinanceOptions(kind, search, value, signal), [kind, search, value]);
 const { data, error, refresh } = useAdminQuery(loader, kind + search + value);
 return <Popover open={open} onOpenChange={setOpen}><PopoverTrigger asChild><Button variant="outline" role="combobox" aria-expanded={open} aria-label={"Filter " + kind} className="h-9 w-60 justify-between font-normal"><span className="truncate">{value === "all" ? "All " + kind + "s" : data?.selected_name ?? "U-" + value}</span><ChevronsUpDown className="size-4 shrink-0 opacity-50" /></Button></PopoverTrigger><PopoverContent side="bottom" align="start" className="w-80 p-0"><Command shouldFilter={false}><CommandInput value={search} onValueChange={setSearch} placeholder={"Search " + kind + "s…"} /><CommandList><CommandGroup><CommandItem value="all" onSelect={() => { onChange("all"); onRelated?.("all"); setOpen(false); }}>All {kind}s{value === "all" && <Check className="ml-auto" />}</CommandItem>{data?.data.map(a => <CommandItem key={a.id} value={String(a.id)} onSelect={() => { onChange(String(a.id)); setOpen(false); }}><div className="min-w-0 flex-1"><p>{a.name}{a.deleted ? " · Deleted" : ""}</p><p className="break-all text-xs text-muted-foreground">{a.email} · U-{a.id}</p></div>{value === String(a.id) && <Check />}</CommandItem>)}</CommandGroup>{data?.data.length === 0 && <CommandEmpty>No matching accounts.</CommandEmpty>}{!data && !error && <p className="p-3 text-xs">Loading accounts…</p>}{error && <div className="p-3"><p role="alert" className="text-xs text-destructive">{error}</p><Button variant="outline" size="sm" onClick={refresh}>Retry</Button></div>}</CommandList></Command></PopoverContent></Popover>;
}
export function FinanceRelatedFilter({ kind, account, value, onChange }: { kind: "advertiser" | "publisher"; account: string; value: string; onChange: (v: string) => void }) {
 const [open, setOpen] = useState(false);
 const loader = useCallback((signal: AbortSignal) => getFinanceOptions(kind, "", account, signal), [kind, account]);
 const { data, error, refresh } = useAdminQuery(loader, kind + account);
 const noun = kind === "publisher" ? "servers" : "campaigns";
 return <Popover open={open} onOpenChange={setOpen}><PopoverTrigger asChild><Button role="combobox" aria-expanded={open} variant="outline" className="h-9 w-60 justify-between font-normal" disabled={account === "all"} aria-label={"Filter " + noun}><span className="truncate">{value === "all" ? "All " + noun : data?.related.find(r => String(r.id) === value)?.name ?? (kind === "publisher" ? "SRV-" : "CMP-") + value}</span><ChevronsUpDown className="size-4 shrink-0 opacity-50" /></Button></PopoverTrigger><PopoverContent align="start" side="bottom" className="w-80 p-0"><Command><CommandInput placeholder={"Search " + noun + "…"} /><CommandList><CommandGroup><CommandItem onSelect={() => { onChange("all"); setOpen(false); }}>All {noun}</CommandItem>{data?.related.map(r => <CommandItem key={r.id} value={r.name + " " + r.id} onSelect={() => { onChange(String(r.id)); setOpen(false); }}>{r.name}{value === String(r.id) && <Check className="ml-auto" />}</CommandItem>)}</CommandGroup>{error ? <div className="p-3"><p role="alert" className="text-xs text-destructive">{error}</p><Button variant="outline" size="sm" onClick={refresh}>Retry</Button></div> : <CommandEmpty>No matching {noun}.</CommandEmpty>}</CommandList></Command></PopoverContent></Popover>;
}
