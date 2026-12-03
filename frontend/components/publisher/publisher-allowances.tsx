'use client';
import type { PublisherTrust } from '@/lib/publisher-trust';
export function PublisherAllowances({trust}:{trust:PublisherTrust}) {
 return <section aria-label="Publisher allowances" className="space-y-4 rounded-lg border bg-card p-5"><div className="flex flex-wrap justify-between gap-2"><h2 className="font-semibold">{trust.tier?.name??'Tier unavailable'} · Ad allowance</h2><span className="text-sm text-muted-foreground">{trust.serving_paused_at?'Serving paused for review':trust.review_hold_at?'Earnings held for review':'Across all servers'}</span></div>
 {!trust.tier&&<p role="alert" className="text-sm text-destructive">Ad delivery is unavailable. Contact support.</p>}
 {trust.serving_paused_at&&<p role="status" className="text-sm">Ad serving is paused while we review your traffic. Your account remains available.</p>}
 <div className="grid gap-4 sm:grid-cols-2">{(['hour','day'] as const).map(kind=>{const u=trust.usage[kind];return <div key={kind}><p className="text-sm font-medium">{kind==='hour'?'Hourly':'Daily'} impressions: {u.remaining.toLocaleString()} remaining</p><p className="mt-1 text-xs text-muted-foreground">{u.used.toLocaleString()} used · {u.reserved.toLocaleString()} reserved · {u.limit.toLocaleString()} limit</p><p className="mt-1 text-xs text-muted-foreground">Resets {new Date(u.resets_at).toLocaleString('en-GB',{timeZone:'UTC'})} UTC</p></div>;})}</div>
 {!trust.serving_paused_at&&(trust.usage.hour.remaining===0||trust.usage.day.remaining===0||trust.financial?.remaining===0)&&<p role="status" className="text-sm">Your current allowance has been reached. Ads resume when capacity becomes available.</p>}
 {trust.financial&&<p className="text-xs text-muted-foreground">Financial allowance remaining: {'$'}{(trust.financial.remaining/1000000).toFixed(2)} of {'$'}{(trust.financial.limit/1000000).toFixed(2)}. Pending deliveries and reports also use this allowance.</p>}
 </section>;
}
