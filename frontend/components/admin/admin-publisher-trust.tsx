"use client";

import { useEffect, useState } from "react";
import { CheckCircle2, ChevronRight, Pause, Pencil, Play, RefreshCw, X } from "lucide-react";
import { Switch, Toast } from "radix-ui";
import { PublisherAllowances } from "@/components/publisher/publisher-allowances";
import { Button } from "@/components/ui/button";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import { exactUsd } from "@/lib/admin-finance";
import { adminCan } from "@/lib/auth";
import { getPublisherTrust, listTrustTiers, updatePublisherTrust, type AdminPublisherTrustData, type TrustTier } from "@/lib/publisher-trust";
import { useAdmin } from "./admin-shell";

const actions = {
  tier: {
    title: "Edit trust tier", submit: "Save changes", success: "Trust tier settings saved.",
    description: "Saving changes restarts the promotion period.",
  },
  pause: {
    title: "Pause publisher?", submit: "Pause publisher", success: "Publisher paused.",
    description: "This stops ad delivery, new impression reports, earnings settlement and payouts across all servers. Accepted reports continue through validation.",
  },
  resume: {
    title: "Resume publisher?", submit: "Resume publisher", success: "Publisher resumed.",
    description: "This lifts the publisher pause. User and server restrictions still apply.",
  },
  reverse: {
    title: "Reverse unpaid impressions?", submit: "Confirm reversal", success: "Unpaid impressions reversed. Publisher remains paused.",
    description: "This credits advertisers and removes the corresponding earnings and platform fees. Impressions with any paid earnings are excluded. This cannot be undone.",
  },
};
type Action = keyof typeof actions;
type Trust = AdminPublisherTrustData;

function date(value: string, time = false) {
  return new Date(value).toLocaleString("en-US", {
    dateStyle: "medium", timeStyle: time ? "short" : undefined, timeZone: "UTC",
  }) + (time ? " UTC" : "");
}

function PauseDetails({ trust }: { trust: Trust }) {
  const { paused_at, pause_reason, evidence } = trust;
  if (!paused_at) return null;

  const manual = pause_reason === "admin_pause";
  const reason = manual && typeof evidence?.reason === "string" ? evidence.reason
    : pause_reason === "reservation_overreporting" ? "Reported impressions exceeded reserved capacity"
    : pause_reason === "suspicious_invalid_traffic" ? "High rate of suspicious impressions"
    : pause_reason?.replaceAll("_", " ") || "No reason recorded";
  const rows = [
    ["Deliveries over capacity", evidence?.distinct_deliveries],
    ["Reports evaluated", evidence?.evaluated],
    ["Suspicious reports", evidence?.suspicious_invalid],
    ["Review window (minutes)", evidence?.minutes],
  ].filter(([, value]) => typeof value === "number");

  return <>
    <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
      <dt className="text-muted-foreground">Paused on</dt><dd>{date(paused_at, true)}</dd>
      <dt className="text-muted-foreground">Paused by</dt><dd>{manual ? "Administrator" : "Automatic traffic checks"}</dd>
      <dt className="text-muted-foreground">Reason</dt><dd className="min-w-0 whitespace-pre-wrap wrap-anywhere">{reason}</dd>
    </dl>
    {rows.length > 0 && <details className="group text-sm">
      <summary className="flex cursor-pointer list-none items-center gap-1 font-medium">
        <ChevronRight className="size-4 group-open:rotate-90" />View evidence
      </summary>
      <dl className="mt-2 space-y-2 rounded-md bg-muted/50 p-3">
        {rows.map(([label, value]) => <div key={String(label)} className="flex justify-between gap-3">
          <dt className="text-muted-foreground">{String(label)}</dt><dd>{Number(value).toLocaleString("en-US")}</dd>
        </div>)}
      </dl>
    </details>}
  </>;
}

export function AdminPublisherTrust({ id }: { id: string }) {
  const admin = useAdmin();
  return adminCan(admin, "admin.servers.manage") ? <PublisherControls key={id} id={id} /> : null;
}

function PublisherControls({ id }: { id: string }) {
  const [trust, setTrust] = useState<Trust>();
  const [action, setAction] = useState<Action>();
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");
  const [refresh, setRefresh] = useState(0);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    const controller = new AbortController();
    getPublisherTrust(id, controller.signal).then(({ data }) => {
      if (!controller.signal.aborted) setTrust(data);
    }).catch(e => {
      if (!controller.signal.aborted) setError(e instanceof Error ? e.message : "Unable to load publisher details.");
    }).finally(() => {
      if (!controller.signal.aborted) setLoading(false);
    });
    return () => controller.abort();
  }, [id, refresh]);

  function reload() {
    setError("");
    setLoading(true);
    setRefresh(n => n + 1);
  }

  const failure = error && <div role="alert" className="flex items-center gap-3 text-sm text-destructive">
    {error}<Button variant="outline" size="sm" onClick={reload}>Retry</Button>
  </div>;
  if (!trust) return failure || <p role="status" className="text-sm text-muted-foreground">Loading publisher details…</p>;

  const paused = !!trust.paused_at;
  const reversal = trust.reversal;
  return <>
    {failure}
    <PublisherAllowances trust={trust} adminActions={
      <Button variant="ghost" size="icon-sm" aria-label="Refresh publisher details" title="Refresh publisher details" disabled={loading} onClick={reload}>
        <RefreshCw className={loading ? "animate-spin" : ""} />
      </Button>
    } />
    <div className="grid items-start gap-6 lg:grid-cols-2">
      <section className="space-y-4 rounded-lg border bg-card p-5">
        <div className="flex items-center justify-between gap-2">
          <h2 className="font-semibold">Trust tier</h2>
          <Button size="sm" variant="outline" aria-label="Edit trust tier" disabled={loading} onClick={() => setAction("tier")}><Pencil />Edit</Button>
        </div>
        <dl className="space-y-3 text-sm">
          <div className="flex justify-between gap-3"><dt className="text-muted-foreground">Current tier</dt><dd className="font-medium">{trust.tier?.name ?? "Unassigned"}</dd></div>
          <div className="flex justify-between gap-3"><dt className="text-muted-foreground">Automatic promotion</dt><dd>{trust.automatic_promotion ? "Enabled" : "Disabled"}</dd></div>
          <div className="flex justify-between gap-3"><dt className="text-muted-foreground">Tier since</dt><dd>{trust.tier_entered_at ? date(trust.tier_entered_at) : "Not started"}</dd></div>
        </dl>
      </section>
      <section className="space-y-4 rounded-lg border bg-card p-5">
        <div className="flex min-h-7 items-center justify-between gap-2">
          <h2 className="font-semibold">Publisher activity</h2>
          <span className="inline-flex items-center gap-1.5 text-sm font-medium">
            <span className={paused ? "size-2 rounded-full bg-amber-500" : "size-2 rounded-full bg-emerald-500"} />
            {paused ? "Paused" : "Active"}
          </span>
        </div>
        {paused ? <PauseDetails trust={trust} /> : <p className="text-sm leading-5 text-muted-foreground">Ad delivery and monetization are enabled at the publisher level.</p>}
        {reversal?.blocked && <p role="status" className="text-sm text-muted-foreground">{reversal.blocked}</p>}
        {reversal && !("blocked" in reversal) && reversal.impression_count === 0 && <p className="text-sm text-muted-foreground">No unpaid impressions to reverse.</p>}
        <div className="flex flex-wrap gap-2">
          <Button variant="outline" disabled={loading} onClick={() => setAction(paused ? "resume" : "pause")}>
            {paused ? <Play /> : <Pause />}{paused ? "Resume publisher" : "Pause publisher"}
          </Button>
          {paused && reversal && !("blocked" in reversal) && reversal.impression_count > 0 && <Button variant="destructive" disabled={loading} onClick={() => setAction("reverse")}>Reverse unpaid impressions</Button>}
        </div>
      </section>
    </div>
    {action && <ActionDialog id={id} action={action} trust={trust} close={() => setAction(undefined)}
      saved={data => {
        setTrust(data);
        setAction(undefined);
        setError("");
        setNotice(actions[action].success);
      }} />}
    <Toast.Provider>
      {notice && <Toast.Root key={trust.trust_version} onOpenChange={open => { if (!open) setNotice(""); }}
        className="flex items-center gap-3 rounded-lg border bg-popover p-4 text-sm text-popover-foreground shadow-lg">
        <CheckCircle2 className="size-4 text-emerald-600" /><Toast.Title>{notice}</Toast.Title>
        <Toast.Close aria-label="Dismiss" className="ml-auto"><X className="size-4" /></Toast.Close>
      </Toast.Root>}
      <Toast.Viewport className="fixed right-4 bottom-4 z-50 max-w-[calc(100vw-2rem)] outline-none" />
    </Toast.Provider>
  </>;
}

function ActionDialog({ id, action, trust, close, saved }: {
  id: string; action: Action; trust: Trust; close: () => void; saved: (data: Trust) => void;
}) {
  const [tiers, setTiers] = useState<TrustTier[]>();
  const [tier, setTier] = useState(String(trust.tier?.id ?? ""));
  const [automatic, setAutomatic] = useState(trust.automatic_promotion);
  const [reason, setReason] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const editing = action === "tier";
  const copy = actions[action];
  const preview = action === "reverse" && trust.reversal && !("blocked" in trust.reversal) ? trust.reversal : undefined;

  useEffect(() => {
    if (!editing) return;
    const controller = new AbortController();
    listTrustTiers(controller.signal).then(({ data }) => {
      if (!controller.signal.aborted) setTiers(data.filter(item => item.is_active));
    }).catch(e => {
      if (!controller.signal.aborted) setError(e instanceof Error ? e.message : "Unable to load tiers.");
    });
    return () => controller.abort();
  }, [editing]);

  const selected = tiers?.find(item => String(item.id) === tier);
  const unchanged = selected?.id === trust.tier?.id && automatic === trust.automatic_promotion;
  const disabled = busy || (action === "reverse" && !preview) || !reason.trim() || (editing && (!selected || unchanged));

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    if (disabled) return;
    setBusy(true);
    setError("");
    try {
      const { data } = await updatePublisherTrust(id, {
        action, version: trust.trust_version, reason: reason.trim(),
        ...(preview && { token: preview.token }),
        ...(editing && { tier_id: Number(tier), automatic_promotion: automatic }),
      });
      saved(data);
    } catch (e) {
      setError(e instanceof Error ? e.message : "Unable to save changes.");
      setBusy(false);
    }
  }

  return <Dialog open onOpenChange={open => { if (!open && !busy) close(); }}>
    <DialogContent showCloseButton={!busy} className="max-h-[90dvh] overflow-y-auto">
      <DialogHeader>
        <DialogTitle>{copy.title}</DialogTitle>
        <DialogDescription>{copy.description}</DialogDescription>
      </DialogHeader>
      <form className="space-y-5" onSubmit={submit}>
        {preview && <dl className="space-y-2 rounded-md bg-muted/50 p-3 text-sm tabular-nums">
          {[
            ["Unpaid impressions", preview.impression_count.toLocaleString("en-US")],
            ["Released earnings protected after payout", preview.paid_count.toLocaleString("en-US")],
            ["Advertisers affected", preview.advertiser_count.toLocaleString("en-US")],
            ["Advertiser refunds", exactUsd(preview.advertiser_refund_micros)],
            ["Publisher earnings removed", exactUsd(preview.publisher_deduction_micros)],
            ["Platform fees removed", exactUsd(preview.platform_fee_micros)],
          ].map(([label, value]) => <div key={label} className="flex justify-between gap-3"><dt>{label}</dt><dd className="font-medium">{value}</dd></div>)}
        </dl>}
        {editing && <>
          <div className="space-y-2">
            <Label htmlFor="publisher-tier">Trust tier</Label>
            <Select disabled={busy || !tiers?.length} value={selected ? tier : ""} onValueChange={value => {
              const next = tiers?.find(item => String(item.id) === value);
              if (!next) return;
              setTier(value);
              if (next.position < (trust.tier?.position ?? 0)) setAutomatic(false);
            }}>
              <SelectTrigger id="publisher-tier" className="w-full">
                <SelectValue placeholder={!tiers && !error ? "Loading tiers…" : tiers?.length ? "Choose a tier" : "No active tiers available"} />
              </SelectTrigger>
              <SelectContent position="popper">
                {tiers?.map(item => <SelectItem key={item.id} value={String(item.id)}>{item.name}</SelectItem>)}
              </SelectContent>
            </Select>
          </div>
          <div className="flex items-center justify-between gap-3">
            <Label htmlFor="publisher-promotion">Automatic promotion</Label>
            <Switch.Root id="publisher-promotion" checked={automatic} onCheckedChange={setAutomatic} disabled={busy}
              className="flex h-5 w-9 items-center rounded-full bg-muted-foreground/40 p-0.5 outline-none transition-colors focus-visible:ring-2 focus-visible:ring-ring data-[state=checked]:bg-primary">
              <Switch.Thumb className="size-4 rounded-full bg-background shadow-sm transition-transform data-[state=checked]:translate-x-4" />
            </Switch.Root>
          </div>
        </>}
        <div className="space-y-2">
          <Label htmlFor="publisher-reason">Reason for {editing ? "this change" : action === "pause" ? "pausing" : action === "resume" ? "resuming" : "reversal"}</Label>
          <Textarea id="publisher-reason" required maxLength={2000} disabled={busy} value={reason} onChange={e => setReason(e.target.value)} />
        </div>
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
        <DialogFooter>
          <Button type="button" variant="outline" disabled={busy} onClick={close}>Cancel</Button>
          <Button type="submit" variant={action === "reverse" ? "destructive" : "default"} disabled={disabled}>
            {busy ? "Saving…" : copy.submit}
          </Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>;
}
