"use client";

import { useEffect, useState } from "react";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "@/components/ui/dialog";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from "@/components/ui/command";
import { Popover, PopoverContent, PopoverTrigger } from "@/components/ui/popover";
import { Building2, Check, ChevronsUpDown, TriangleAlert } from "lucide-react";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { ApiError } from "@/lib/auth";
import { countryName, getMyMethodDetails, getMyPayoutMethod, methodLabels, methodTypes, saveMyPayoutMethod, type MethodDetails, type MethodOptions, type MethodType, type PayoutMethod } from "@/lib/publisher-payout-methods";

// Wise and Western Union marks are from Simple Icons (CC0).
function PayoutMethodLogo({ method }: { method: MethodType }) {
  if (method === "bank_transfer") return <Building2 aria-hidden="true" className="size-6 text-muted-foreground" />;
  if (method === "visa_direct") return <span aria-hidden="true" className="text-lg font-black italic leading-6 tracking-tighter text-muted-foreground">VISA</span>;
  return <svg aria-hidden="true" viewBox="0 0 24 24" className="size-6 fill-current text-muted-foreground">
    <path d={method === "wise" ? "M6.488 7.469L0 15.05h11.585l1.301-3.576H7.922l3.033-3.507.01-.092L8.993 4.48h8.873l-6.878 18.925h4.706L24 .595H2.543z" : "M15.799 5.188h5.916L24 9.155l-4.643 8.043c-1.246 2.153-3.28 2.153-4.526 0L7.893 5.188h5.919l4.273 7.39a1.127 1.127 0 0 0 1.981.002l-4.267-7.392ZM0 5.188h5.921l6.237 10.802-.697 1.204c-1.246 2.153-3.285 2.153-4.531 0L0 5.188Z"} />
  </svg>;
}

function CountrySelector({ value, countries, onChange, disabled }: { value: string; countries: string[]; onChange: (value: string) => void; disabled: boolean }) {
  const [open, setOpen] = useState(false);
  const [search, setSearch] = useState("");
  return <div className="space-y-2">
    <Label htmlFor="payout-country">Country of residence</Label>
    <Popover open={open} onOpenChange={next => { setOpen(next); if (!next) setSearch(""); }}>
      <PopoverTrigger asChild><Button id="payout-country" type="button" variant="outline" role="combobox" aria-label="Country of residence" aria-expanded={open} disabled={disabled} className="w-full justify-between font-normal">
        <span className="truncate">{countryName(value)}</span><ChevronsUpDown className="size-4 shrink-0 opacity-50" />
      </Button></PopoverTrigger>
      <PopoverContent align="start" collisionPadding={16} className="w-[var(--radix-popover-trigger-width)] p-0">
        <Command><CommandInput placeholder="Search countries…" value={search} onValueChange={setSearch} />
          <CommandList><CommandEmpty>No countries found.</CommandEmpty><CommandGroup>
            {countries.map(code => <CommandItem key={code} value={`${countryName(code)} ${code}`} onSelect={() => { onChange(code); setOpen(false); setSearch(""); }}>
              <span className="flex-1">{countryName(code)}</span>{value === code && <Check className="size-4" />}
            </CommandItem>)}
          </CommandGroup></CommandList>
        </Command>
      </PopoverContent>
    </Popover>
  </div>;
}

export function PayoutMethodSettings() {
  const [method, setMethod] = useState<PayoutMethod | null>(null);
  const [options, setOptions] = useState<MethodOptions | null>(null);
  const [open, setOpen] = useState(false);
  const [details, setDetails] = useState<MethodDetails>({});
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [attempt, setAttempt] = useState(0);
  const [message, setMessage] = useState("");
  useEffect(() => {
    const controller = new AbortController();
    getMyPayoutMethod(controller.signal).then(result => { setMethod(result.data); setOptions(result.options); }).catch(e => {
      if (!controller.signal.aborted) setError(e instanceof Error ? e.message : "Unable to load payout settings.");
    });
    return () => controller.abort();
  }, [attempt]);

  async function edit() {
    setError(""); setMessage(""); setBusy(true);
    try {
      setDetails(method ? (await getMyMethodDetails()).details : {});
      setOpen(true);
    } catch (e) { setError(e instanceof Error ? e.message : "Unable to load payout details."); }
    finally { setBusy(false); }
  }
  return <section className="space-y-4 rounded-lg border bg-card p-5" aria-labelledby="payout-method-title">
    <div className="flex flex-wrap items-center justify-between gap-3"><div><h2 id="payout-method-title" className="font-semibold">Payout method</h2><p className="mt-1 text-sm text-muted-foreground">Set one primary destination for your USD earnings.</p></div>
      {options && method?.status !== "invalid" && <Button variant="outline" disabled={busy} onClick={edit}>{method ? "Edit method" : "Add payout method"}</Button>}
    </div>
    {error && <p role="alert" className="text-sm text-destructive">{error} {!options && <Button size="sm" variant="outline" onClick={() => { setError(""); setAttempt(v => v + 1); }}>Retry</Button>}</p>}
    {message && <p role="status" className="text-sm text-muted-foreground">{message}</p>}
    {!options && !error && <p className="text-sm text-muted-foreground">Loading payout settings…</p>}
    {method?.status === "invalid" ? <div role="alert" className="space-y-3 rounded-lg border border-destructive/25 bg-destructive/5 p-4">
      <div className="flex items-start gap-3"><TriangleAlert aria-hidden="true" className="mt-0.5 size-5 shrink-0 text-destructive" />
        <div className="min-w-0 flex-1 space-y-1"><div className="flex flex-wrap items-center gap-2"><p className="font-medium text-destructive">Payout method needs attention</p><Badge variant="outline" className="border-destructive/30 text-destructive">Invalid</Badge></div>
          <p className="text-sm">{methodLabels[method.method]} · {countryName(method.country_code)}</p>
          {method.review_note && <p className="break-words text-sm text-muted-foreground">{method.review_note}</p>}
          <p className="text-sm text-muted-foreground">Update your details to reactivate this method for payouts.</p>
        </div>
      </div>
      <Button variant="outline" disabled={busy} onClick={edit}>Update payout details</Button>
    </div> : method && <div className="flex flex-wrap items-center justify-between gap-3 rounded-md bg-muted/40 p-3">
      <div><p className="font-medium">{methodLabels[method.method]}</p><p className="mt-1 text-sm text-muted-foreground">{method.beneficiary_name} · {countryName(method.country_code)} · {method.display_hint}</p></div>
      <Badge variant="outline">Active</Badge>
      {method.review_note && <p className="w-full text-sm text-muted-foreground">{method.review_note}</p>}
    </div>}
    {!method && options && <p className="text-sm text-muted-foreground">No payout method configured.</p>}
    {open && options && <MethodDialog method={method} details={details} options={options} onClose={() => setOpen(false)} onSaved={(updated, msg) => { setMethod(updated); setOpen(false); setMessage(msg); }} />}
  </section>;
}

function MethodDialog({ method, details, options, onClose, onSaved }: { method: PayoutMethod | null; details: MethodDetails; options: MethodOptions; onClose: () => void; onSaved: (method: PayoutMethod, message: string) => void }) {
  const [type, setType] = useState<MethodType>(method?.method === "visa_direct" && (!options.visa_collection_url || !options.visa_countries.includes(method.country_code)) ? "wise" : method?.method ?? "wise");
  const [country, setCountry] = useState(method?.country_code ?? "US");
  const [wiseType, setWiseType] = useState(details.type === "email" ? "email" : "bank");
  const [values, setValues] = useState<MethodDetails>(details);
  const [name, setName] = useState(method?.beneficiary_name ?? "");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [fields, setFields] = useState<Record<string, string[]>>({});
  const visaAvailable = !!options.visa_collection_url && options.visa_countries.includes(country);
  const setField = (key: string, value: string) => setValues(v => ({ ...v, [key]: value }));
  function field(key: string, label: string, placeholder = "") {
    return <div className="space-y-2" key={key}><Label htmlFor={`payout-${key}`}>{label}</Label><Input id={`payout-${key}`} value={values[key] ?? ""} placeholder={placeholder} onChange={e => setField(key, e.target.value)} required disabled={busy} autoComplete="off" />
      {fields[`details.${key}`] && <p className="text-xs text-destructive">{fields[`details.${key}`][0]}</p>}</div>;
  }
  async function submit(event: React.FormEvent) {
    event.preventDefault(); setBusy(true); setError(""); setFields({});
    const keys = type === "visa_direct" ? ["phone", "last_four", "collection_reference"] : type === "western_union" ? ["phone"] : type === "wise" && wiseType === "email" ? ["email"] : ["bank_name", "account_number", "address", ...(country === "US" ? ["routing_number", "account_type"] : ["swift_bic"])];
    const payload: MethodDetails = Object.fromEntries(keys.map(key => [key, values[key] ?? ""]));
    if (type === "wise") payload.type = wiseType;
    try {
      const result = await saveMyPayoutMethod({ version: method?.version ?? 0, method: type, country_code: country, beneficiary_name: name, details: payload });
      onSaved(result.data, result.message);
    } catch (e) { setError(e instanceof Error ? e.message : "Unable to save payout method."); if (e instanceof ApiError) setFields(e.errors); }
    finally { setBusy(false); }
  }
  const bank = type === "bank_transfer" || (type === "wise" && wiseType === "bank");
  return <Dialog open onOpenChange={v => { if (!v && !busy) onClose(); }}><DialogContent showCloseButton={!busy} className="flex max-h-[calc(100dvh-2rem)] flex-col gap-0 overflow-hidden p-0 sm:max-w-lg">
    <DialogHeader className="px-6 pt-6 pb-3 pr-10"><DialogTitle>{method ? "Edit payout method" : "Add payout method"}</DialogTitle><DialogDescription>Save the details used for your payouts.</DialogDescription></DialogHeader>
    <form onSubmit={submit} className="flex min-h-0 flex-col">
      <div className="min-h-0 space-y-5 overflow-y-auto px-6 py-3">
      <CountrySelector value={country} countries={options.countries} disabled={busy} onChange={v => { if (v !== country) { setCountry(v); setValues({}); if (type === "visa_direct") setType("wise"); } }} />
      <Tabs value={type} onValueChange={v => { setType(v as MethodType); setValues({}); setFields({}); }} className="gap-5">
        <div className="space-y-2"><p className="text-sm font-medium">Payout method</p>
          <TabsList aria-label="Payout method" className={`grid w-full grid-cols-2 gap-1.5 bg-transparent p-0 shadow-none ${visaAvailable ? "sm:grid-cols-4" : "sm:grid-cols-3"}`}>
            {methodTypes.filter(m => m !== "visa_direct" || visaAvailable).map(m => <TabsTrigger key={m} value={m} disabled={busy} className="h-auto min-h-16 min-w-0 flex-col gap-1.5 whitespace-normal rounded-lg border border-input bg-background px-1.5 py-2 text-xs font-medium text-foreground hover:bg-muted data-[state=active]:border-foreground/60 data-[state=active]:bg-muted data-[state=active]:shadow-sm">
              <PayoutMethodLogo method={m} /><span>{methodLabels[m]}</span>
            </TabsTrigger>)}
          </TabsList>
        </div>
        <TabsContent value={type} className="space-y-4 rounded-xl border border-border bg-muted/40 p-4">
          <div className="space-y-1"><h3 className="text-sm font-semibold">Payout details</h3><p className="text-xs text-muted-foreground">Enter the details for {methodLabels[type]}.</p></div>
      <div className="space-y-2"><Label htmlFor="beneficiary-name">Legal beneficiary name</Label><Input id="beneficiary-name" value={name} onChange={e => setName(e.target.value)} required maxLength={255} disabled={busy} /></div>
      {type === "wise" && <div className="space-y-2"><Label>Receive via</Label><Select value={wiseType} onValueChange={setWiseType}><SelectTrigger aria-label="Wise destination" className="w-full"><SelectValue /></SelectTrigger><SelectContent><SelectItem value="bank">Bank account</SelectItem><SelectItem value="email">Wise email</SelectItem></SelectContent></Select></div>}
      {type === "wise" && wiseType === "email" && field("email", "Wise email")}
      {bank && <>{field("bank_name", "Bank name")}{field("address", "Beneficiary address")}{field("account_number", country === "US" ? "Account number" : "IBAN")}
        {country === "US" ? <>{field("routing_number", "Routing number")}<div className="space-y-2"><Label>Account type</Label><Select value={values.account_type ?? ""} onValueChange={v => setField("account_type", v)}><SelectTrigger aria-label="Account type" className="w-full"><SelectValue placeholder="Select account type" /></SelectTrigger><SelectContent><SelectItem value="checking">Checking</SelectItem><SelectItem value="savings">Savings</SelectItem></SelectContent></Select></div></> : field("swift_bic", "SWIFT / BIC")}</>}
      {type === "western_union" && <>{field("phone", "Phone number", "+12345678900")}<p className="text-xs text-muted-foreground">Western Union cash pickup. Your name must match your ID.</p></>}
      {type === "visa_direct" && <><p className="text-sm text-muted-foreground">Collect your card number through the secure channel, then enter its reference here.</p><a href={options.visa_collection_url!} target="_blank" rel="noopener noreferrer" className="text-sm underline">Open secure card collection</a>{field("phone", "Phone number", "+12345678900")}{field("last_four", "Card last four digits")}{field("collection_reference", "Secure collection reference")}</>}
        </TabsContent>
      </Tabs>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      </div>
      <DialogFooter className="mx-0 mb-0 shrink-0 flex-row flex-wrap justify-end rounded-none rounded-b-xl px-6 py-4"><Button type="button" variant="outline" disabled={busy} onClick={onClose}>Cancel</Button><Button type="submit" disabled={busy}>{busy ? "Saving…" : "Save method"}</Button></DialogFooter>
    </form>
  </DialogContent></Dialog>;
}
