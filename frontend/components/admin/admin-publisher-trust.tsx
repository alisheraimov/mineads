'use client';
import { useEffect,useState } from 'react';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { adminCan } from '@/lib/auth';
import { getPublisherTrust,listTrustTiers,updatePublisherTrust,type PublisherTrust,type TrustTier } from '@/lib/publisher-trust';
import { useAdmin } from './admin-shell';
import { PublisherAllowances } from '@/components/publisher/publisher-allowances';
export function AdminPublisherTrust({id}:{id:string}) {
 const admin=useAdmin(); const allowed=adminCan(admin,'admin.servers.manage');
 const [trust,setTrust]=useState<PublisherTrust>(); const [tiers,setTiers]=useState<TrustTier[]>([]); const [tier,setTier]=useState(''); const [automatic,setAutomatic]=useState(true); const [reason,setReason]=useState(''); const [error,setError]=useState(''); const [notice,setNotice]=useState(''); const [busy,setBusy]=useState(false); const [attempt,setAttempt]=useState(0);
 useEffect(()=>{if(!allowed)return;const c=new AbortController();Promise.all([getPublisherTrust(id,c.signal),listTrustTiers(c.signal)]).then(([t,options])=>{if(c.signal.aborted)return;setTrust(t.data);setTiers(options.data);setTier(String(t.data.tier?.id??''));setAutomatic(t.data.automatic_promotion);setError('');}).catch(e=>{if(!c.signal.aborted)setError(e instanceof Error?e.message:'Unable to load trust settings.');});return()=>c.abort();},[id,allowed,attempt]);
 if(!allowed)return null;
 async function act(action:string){if(!trust||!reason.trim())return;setBusy(true);setError('');setNotice('');try{const r=await updatePublisherTrust(id,{action,version:trust.trust_version,reason,tier_id:Number(tier),automatic_promotion:automatic});setTrust(r.data);setReason('');setNotice('Publisher settings updated.');}catch(e){setError(e instanceof Error?e.message:'Unable to save.');}finally{setBusy(false);}}
 return <section className="space-y-4 rounded-lg border bg-card p-5"><div className="flex items-center justify-between"><h2 className="font-semibold">Publisher trust controls</h2><Button size="sm" variant="outline" disabled={busy} onClick={()=>setAttempt(v=>v+1)}>Refresh</Button></div>{error&&<p role="alert" className="text-sm text-destructive">{error}</p>}{notice&&<p role="status" className="text-sm">{notice}</p>}{trust?<><PublisherAllowances trust={trust}/>{trust.evidence&&<details className="text-sm"><summary>Review evidence: {trust.pause_reason?.replaceAll('_',' ')}</summary><pre className="mt-2 overflow-auto rounded bg-muted p-3 text-xs">{JSON.stringify(trust.evidence,null,2)}</pre></details>}
 <div className="space-y-2"><Label htmlFor="publisher-tier">Trust tier</Label><select id="publisher-tier" className="h-9 w-full rounded-md border bg-background px-3 text-sm" value={tier} onChange={e=>{const selected=tiers.find(t=>t.id===Number(e.target.value));setTier(e.target.value);if(selected&&selected.position<(trust.tier?.position??0))setAutomatic(false);}} disabled={busy}>{tiers.filter(t=>t.is_active).map(t=><option key={t.id} value={t.id}>{t.name}</option>)}</select></div>
 <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={automatic} onChange={e=>setAutomatic(e.target.checked)} disabled={busy}/>Automatic promotion enabled</label>
 <div className="space-y-2"><Label htmlFor="publisher-trust-reason">Reason for this action</Label><Textarea id="publisher-trust-reason" value={reason} onChange={e=>setReason(e.target.value)} maxLength={2000} disabled={busy}/></div>
 <div className="flex flex-wrap gap-2"><Button disabled={busy||!reason.trim()} onClick={()=>void act('tier')}>Save tier settings</Button>
 {trust.publisher_status==='active' && (
   <Button variant="outline" disabled={busy||!reason.trim()} onClick={()=>void act(trust.paused_at?'resume':'pause')}>
     {trust.paused_at?'Resume publisher':'Pause publisher'}
   </Button>
 )}
 {trust.paused_at && <Button variant="destructive" disabled={busy||!reason.trim()||!!trust.evidence?.reject_held} onClick={()=>void act('reject_held')}>Reject held reports</Button>}
 {trust.publisher_status==='active'?<Button variant="destructive" disabled={busy||!reason.trim()} onClick={()=>void act('suspend')}>Suspend publisher</Button>:<Button variant="outline" disabled={busy||!reason.trim()} onClick={()=>void act('reactivate')}>Reactivate publisher account</Button>}</div><p className="text-xs text-muted-foreground">Saving tier settings restarts the promotion period. Resuming restores delivery and payouts and returns held reports to validation. Rejection runs in batches and must finish before resuming. Reactivating a suspended account leaves it paused.</p></>:!error&&<p className="text-sm">Loading trust settings…</p>}</section>;
}
