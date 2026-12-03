import Link from 'next/link';
import { AdminPublisherTrust } from '@/components/admin/admin-publisher-trust';
export default async function Page({params}:{params:Promise<{id:string}>}){const {id}=await params;return <div className="space-y-6"><Link href="/admin/publishers" className="text-sm underline">Back to publishers</Link><h1 className="text-2xl font-semibold">Publisher U-{id}</h1><AdminPublisherTrust id={id}/></div>;}
