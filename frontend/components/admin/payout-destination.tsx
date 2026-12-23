"use client";

import { useState } from "react";
import { Button } from "@/components/ui/button";
import { recordPayoutOutcome, type FinancePayoutDetail } from "@/lib/admin-finance";
import { countryName, getPayoutDestination, methodLabels, type PayoutDestination } from "@/lib/publisher-payout-methods";
import { DestinationDetails } from "./admin-payout-methods";
import { UserPanel } from "./user-shared";

export function PayoutDestinationPanel({ payout, onUpdated }: { payout: FinancePayoutDetail; onUpdated: () => void }) {
  const [destination, setDestination] = useState<PayoutDestination | null>(null);
  const [busy, setBusy] = useState(false), [error, setError] = useState("");
  const [confirm, setConfirm] = useState(false);
  async function reveal() {
    setBusy(true); setError("");
    try { setDestination((await getPayoutDestination(payout.id)).destination); }
    catch (e) { setError(e instanceof Error ? e.message : "Unable to reveal destination."); }
    finally { setBusy(false); }
  }
  async function bind() {
    setBusy(true); setError("");
    try { await recordPayoutOutcome(payout.id, { revision: payout.revision, action: "rebind" }); setDestination(null); setConfirm(false); onUpdated(); }
    catch (e) { setError(e instanceof Error ? e.message : "Unable to attach destination."); }
    finally { setBusy(false); }
  }
  return <UserPanel title="Payout destination" description="The destination is saved as a snapshot on this payout.">
    {payout.destination_current && payout.destination_method ? <><p className="text-sm font-medium">{methodLabels[payout.destination_method]}</p>
      {payout.can_manage && (destination ? <><p className="text-sm">{destination.beneficiary_name} · {countryName(destination.country_code)}</p><DestinationDetails details={destination.details} /><Button variant="outline" size="sm" onClick={() => setDestination(null)}>Hide details</Button></> : <Button variant="outline" size="sm" disabled={busy} onClick={reveal}>Reveal destination</Button>)}
    </> : <><p className="text-sm text-muted-foreground">An active destination needs to be attached before payment. Ask the publisher to update their payout method if needed.</p>
      {payout.can_manage && payout.status === "pending" && payout.can_bind_destination && (confirm ? <div className="space-y-2"><p className="text-sm">Confirm no transfer was sent to the previous destination before attaching the current active destination.</p><div className="flex gap-2"><Button size="sm" disabled={busy} onClick={bind}>Confirm destination</Button><Button size="sm" variant="outline" onClick={() => setConfirm(false)}>Cancel</Button></div></div> : <Button size="sm" variant="outline" onClick={() => setConfirm(true)}>Attach active destination</Button>)}
    </>}
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
  </UserPanel>;
}
