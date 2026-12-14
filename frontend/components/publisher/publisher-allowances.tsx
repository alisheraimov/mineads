"use client";

import { useSyncExternalStore } from "react";
import { Badge } from "@/components/ui/badge";
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover";
import { Tooltip, TooltipContent, TooltipTrigger } from "@/components/ui/tooltip";
import { formatUsd } from "@/lib/money";
import type { PublisherTrust } from "@/lib/publisher-trust";

const number = (value: number) => value.toLocaleString("en-US");
const money = (value: number) => formatUsd(value, { maximumFractionDigits: 6 });

function subscribeToClock(onChange: () => void) {
  const interval = setInterval(onChange, 30_000);
  return () => clearInterval(interval);
}

function resetLabel(timestamp: string, now: number | null) {
  const reset = new Date(timestamp);
  if (now !== null && reset.getTime() <= now) return "Reset time reached · refresh to update";
  if (reset.getUTCHours() === 0 && reset.getUTCMinutes() === 0) return "Resets at midnight UTC";
  if (now === null) return "Resets at " + reset.toLocaleTimeString("en-GB", { hour: "2-digit", minute: "2-digit", timeZone: "UTC" }) + " UTC";
  const minutes = Math.max(1, Math.ceil((reset.getTime() - now) / 60_000));
  return minutes >= 60 ? "Resets in 1 hour" : "Resets in " + minutes + (minutes === 1 ? " minute" : " minutes");
}

type AllowanceBarProps = {
  label: string;
  limit: number;
  used: number;
  reserved: number;
  remaining: number;
  format?: (value: number) => string;
  reservedDescription: string;
  compact?: boolean;
};

function AllowanceBar({ label, limit, used, reserved, remaining, format = number, reservedDescription, compact = false }: AllowanceBarProps) {
  // Preserve each segment's share when a tier reduction leaves commitments above the new limit.
  const scale = Math.max(1, limit, used + reserved + remaining);
  const segments = [
    { label: "Used", value: used, color: "bg-blue-600 dark:bg-blue-500" },
    { label: "Reserved", value: reserved, color: "bg-blue-300 dark:bg-blue-800" },
    { label: "Available", value: remaining, color: "bg-zinc-200 dark:bg-zinc-700" },
  ];
  const summary = segments.map(segment => format(segment.value) + " " + segment.label.toLowerCase()).join(" · ");

  return <Popover>
    <Tooltip>
      <TooltipTrigger asChild>
        <PopoverTrigger asChild>
          <button type="button" aria-label={label + ": " + summary + ". Show allowance details."} className="group block w-full rounded-md text-left outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-4 focus-visible:ring-offset-card">
            <span className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
              <span className="text-sm font-medium">{label}</span>
              <span className="text-xs text-muted-foreground">{compact && <><span className="font-medium tabular-nums text-foreground">{format(remaining)}</span> remaining </>}of {format(limit)}</span>
            </span>
            {!compact && <span className="mt-2 block text-xl font-semibold tabular-nums">{format(remaining)} <span className="text-sm font-normal text-muted-foreground">remaining</span></span>}
            <span aria-hidden="true" className="my-3 flex h-2.5 overflow-hidden rounded-full bg-zinc-200 ring-1 ring-black/5 group-hover:ring-black/15 dark:bg-zinc-700 dark:ring-white/10 dark:group-hover:ring-white/20">
              {segments.map(segment => <span key={segment.label} className={segment.color + " h-full shrink-0"} style={{ width: (segment.value / scale * 100) + "%" }} />)}
            </span>
            <span className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
              {segments.map(segment => <span key={segment.label} className="inline-flex items-center gap-1.5"><span aria-hidden="true" className={segment.color + " size-2 shrink-0 rounded-sm"} />{segment.label} <span className="tabular-nums text-foreground">{format(segment.value)}</span></span>)}
            </span>
          </button>
        </PopoverTrigger>
      </TooltipTrigger>
      <TooltipContent>{label}: {summary}. Select for details.</TooltipContent>
    </Tooltip>
    <PopoverContent align="start" aria-label={label + " details"} className="w-72 space-y-2 p-4">
      <h3 className="font-medium">{label}</h3>
      <dl className="space-y-2 text-sm">
        {segments.map(segment => <div key={segment.label} className="flex justify-between gap-4"><dt className="text-muted-foreground">{segment.label}</dt><dd className="tabular-nums">{format(segment.value)}</dd></div>)}
        <div className="flex justify-between gap-4 border-t pt-2 font-medium"><dt>Limit</dt><dd className="tabular-nums">{format(limit)}</dd></div>
      </dl>
      <p className="text-xs leading-5 text-muted-foreground">{reservedDescription}</p>
    </PopoverContent>
  </Popover>;
}

export function PublisherAllowances({ trust, adminActions }: { trust: PublisherTrust; adminActions?: React.ReactNode }) {
  const now = useSyncExternalStore<number | null>(subscribeToClock, () => Math.floor(Date.now() / 60_000) * 60_000, () => null);
  const financial = trust.financial;

  return <section aria-label="Publisher allowances" className="space-y-5 rounded-lg border bg-card p-5">
    <div className="flex flex-wrap items-center justify-between gap-2">
      <div className="flex flex-wrap items-center gap-2"><h2 className="font-semibold">Ad allowance</h2><Badge variant="secondary">{trust.tier?.name ?? "Tier unavailable"}</Badge></div>
      {adminActions ?? <span className="text-xs text-muted-foreground">{trust.paused_at ? "Publisher paused" : "Across all servers"}</span>}
    </div>
    {!trust.tier && <p role="alert" className="text-sm text-destructive">Ad delivery is unavailable. Contact support.</p>}
    {!adminActions && trust.paused_at && <p role="status" className="text-sm">Ad delivery, impression reporting, earnings settlement and payouts are paused across all servers.</p>}
    <div className="grid gap-6 sm:grid-cols-2 sm:gap-8">
      {(["hour", "day"] as const).map(kind => {
        const usage = trust.usage[kind];
        return <div key={kind} className="space-y-2">
          <AllowanceBar label={kind === "hour" ? "Hourly impressions" : "Daily impressions"} limit={usage.limit} used={usage.used} reserved={usage.reserved} remaining={usage.remaining} reservedDescription="Reserved impressions are set aside for deliveries awaiting reports. Unreported capacity returns when the delivery expires. Used impressions include accepted reports even if later rejected." />
          <Tooltip>
            <TooltipTrigger asChild><span tabIndex={0} className="inline-block rounded-sm text-xs text-muted-foreground outline-none focus-visible:ring-2 focus-visible:ring-ring">{resetLabel(usage.resets_at, now)}</span></TooltipTrigger>
            <TooltipContent>Resets {new Date(usage.resets_at).toLocaleString("en-GB", { dateStyle: "medium", timeStyle: "short", timeZone: "UTC" })} UTC. Refresh to load updated usage.</TooltipContent>
          </Tooltip>
          {usage.used + usage.reserved > usage.limit && <p className="text-xs text-amber-700 dark:text-amber-400">Existing usage and reservations exceed the current limit. New deliveries are paused.</p>}
        </div>;
      })}
    </div>
    {financial && <div className="border-t pt-4">
      <AllowanceBar compact label="Advertiser spend allowance" limit={financial.limit} used={financial.billed_today} reserved={financial.outstanding} remaining={financial.remaining} format={money} reservedDescription="This limits advertiser charges, not your earnings. Reserved funds cover pending deliveries and reports, including earlier days. Only unused capacity or rejected reports release those funds; midnight does not clear outstanding reservations." />
    </div>}
    {!trust.paused_at && (trust.usage.hour.remaining === 0 || trust.usage.day.remaining === 0 || financial?.remaining === 0) && <p role="status" className="text-sm">Your current allowance has been reached. Ads resume when capacity becomes available.</p>}
  </section>;
}
