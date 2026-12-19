'use client';
import {useEffect,useState,type FormEvent} from 'react';
import {Download} from 'lucide-react';
import {Button} from '@/components/ui/button';
import {Input} from '@/components/ui/input';
import {Label} from '@/components/ui/label';
import {Table,TableBody,TableCell,TableHead,TableHeader,TableRow} from '@/components/ui/table';
import {Select,SelectContent,SelectItem,SelectTrigger,SelectValue} from '@/components/ui/select';
import {adminCan,apiRequest,getToken} from '@/lib/auth';
import {useAdmin} from '@/components/admin/admin-shell';

type Release={id:number;version:string;file_size:number;created_at:string};
type ReleaseList={data:Release[];minimum_version:string|null};
const apiUrl=process.env.NEXT_PUBLIC_API_URL??'http://localhost:8000/api';

export function AdminPluginManagement(){
 const admin=useAdmin();const canManage=adminCan(admin,'admin.plugins.manage');
 const [data,setData]=useState<ReleaseList>();const [version,setVersion]=useState('');const [file,setFile]=useState<File>();const [error,setError]=useState('');const [busy,setBusy]=useState(false);const [attempt,setAttempt]=useState(0);
 useEffect(()=>{const controller=new AbortController();apiRequest<ReleaseList>('/admin/plugin-releases',{token:getToken(),signal:controller.signal}).then(setData).catch(e=>{if(!controller.signal.aborted)setError(e instanceof Error?e.message:'Unable to load plugin releases.');});return()=>controller.abort();},[attempt]);
 async function upload(event:FormEvent){event.preventDefault();if(!file)return;setBusy(true);setError('');try{const body=new FormData();body.append('version',version);body.append('file',file);await apiRequest('/admin/plugin-releases',{method:'POST',body,token:getToken()});setVersion('');setFile(undefined);setAttempt(v=>v+1);}catch(e){setError(e instanceof Error?e.message:'Unable to upload release.');}finally{setBusy(false);}}
 async function setMinimum(minimum_version:string|null){setBusy(true);setError('');try{await apiRequest('/admin/plugin-releases/minimum',{method:'PUT',body:JSON.stringify({minimum_version}),token:getToken()});setAttempt(v=>v+1);}catch(e){setError(e instanceof Error?e.message:'Unable to save minimum version.');}finally{setBusy(false);}}
 async function download(release:Release){setError('');try{const response=await fetch(`${apiUrl}/admin/plugin-releases/${release.id}/download`,{headers:{Authorization:`Bearer ${getToken()}`}});if(!response.ok)throw new Error('Unable to download plugin release.');const blob=await response.blob();const url=URL.createObjectURL(blob);const link=document.createElement('a');link.href=url;link.download=`voxelads-plugin-${release.version}.jar`;link.click();URL.revokeObjectURL(url);}catch(e){setError(e instanceof Error?e.message:'Unable to download plugin release.');}}
 return <div className="space-y-6"><header><h1 className="text-2xl font-semibold">Plugin releases</h1><p className="mt-2 text-sm text-muted-foreground">Upload plugin versions and require servers to update before serving ads.</p></header>{error&&<p role="alert" className="text-sm text-destructive">{error}</p>}
 <section className="space-y-4 rounded-lg border bg-card p-5"><div><h2 className="font-medium">Minimum supported version</h2><p className="mt-1 text-sm text-muted-foreground">Servers below this version, or without a reported version, receive no ads.</p></div><div className="flex flex-wrap items-center gap-3"><Select value={data?.minimum_version??'__none'} disabled={!canManage||busy||!data} onValueChange={value=>void setMinimum(value==='__none'?null:value)}><SelectTrigger aria-label="Minimum supported plugin version" className="w-52"><SelectValue/></SelectTrigger><SelectContent><SelectItem value="__none">No minimum version</SelectItem>{data?.data.map(r=><SelectItem key={r.id} value={r.version}>{r.version}</SelectItem>)}</SelectContent></Select><span className="text-xs text-muted-foreground">{canManage?'Applied to the next ad request and plugin config.':'View only'}</span></div></section>
 {canManage&&<form onSubmit={upload} className="grid gap-4 rounded-lg border bg-card p-5 sm:grid-cols-[1fr_1fr_auto] sm:items-end"><div className="space-y-2"><Label htmlFor="plugin-version">Version</Label><Input id="plugin-version" required maxLength={64} placeholder="1.2.3" value={version} onChange={e=>setVersion(e.target.value)}/></div><div className="space-y-2"><Label htmlFor="plugin-file">Plugin JAR (up to 50 MB)</Label><Input id="plugin-file" required type="file" accept=".jar" onChange={e=>setFile(e.target.files?.[0])}/></div><Button disabled={busy||!file}>{busy?'Saving…':'Upload release'}</Button></form>}
 <div className="overflow-auto rounded-lg border bg-card"><Table><TableHeader><TableRow>{['Version','Uploaded','File size',''].map(h=><TableHead key={h}>{h}</TableHead>)}</TableRow></TableHeader><TableBody>{data?.data.map(r=><TableRow key={r.id}><TableCell className="font-medium">{r.version}{r.version===data.minimum_version&&<span className="ml-2 text-xs text-muted-foreground">Minimum supported</span>}</TableCell><TableCell>{new Date(r.created_at+'Z').toLocaleString()}</TableCell><TableCell>{(r.file_size/1024/1024).toFixed(1)} MB</TableCell><TableCell><Button size="sm" variant="outline" onClick={()=>void download(r)}><Download/>Download</Button></TableCell></TableRow>)}{data?.data.length===0&&<TableRow><TableCell colSpan={4} className="py-10 text-center text-muted-foreground">No plugin versions uploaded.</TableCell></TableRow>}</TableBody></Table></div>
 </div>;
}
