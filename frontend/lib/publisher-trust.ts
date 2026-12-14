import { apiRequest, getToken } from '@/lib/auth';
export type TrustTier = { id:number; name:string; position:number; version:number; is_default:boolean; is_active:boolean; hourly_impressions:number; daily_impressions:number; daily_charge_micros:number; minimum_days:number; minimum_valid_impressions:number; maximum_invalid_percent:number };
export type TrustUsage = { limit:number; used:number; reserved:number; remaining:number; resets_at:string };
export type PublisherTrust = { tier:TrustTier|null; tier_entered_at:string|null; automatic_promotion:boolean; paused_at:string|null; pause_reason:string|null; trust_version:number; usage:{hour:TrustUsage;day:TrustUsage}; financial?:{limit:number;billed_today:number;outstanding:number;remaining:number} };
export type AdminPublisherTrustData = PublisherTrust & { evidence: Record<string, unknown> | null; reversal?: {
  blocked: string;
} | {
  blocked?: never;
  token: string;
  impression_count: number;
  paid_count: number;
  advertiser_count: number;
  advertiser_refund_micros: number;
  publisher_deduction_micros: number;
  platform_fee_micros: number;
} };
export const listTrustTiers=(signal?:AbortSignal)=>apiRequest<{data:TrustTier[];can_manage:boolean}>('/admin/publisher-trust-tiers',{token:getToken(),signal});
export const saveTrustTier=(tier:Partial<TrustTier>,reason:string)=>apiRequest<{data:TrustTier}>('/admin/publisher-trust-tiers'+(tier.id?'/'+tier.id:''),{token:getToken(),method:tier.id?'PUT':'POST',body:JSON.stringify({...tier,reason})});
export const getPublisherTrust=(id:string,signal?:AbortSignal)=>apiRequest<{data:AdminPublisherTrustData}>('/admin/publishers/'+id+'/trust',{token:getToken(),signal});
export const updatePublisherTrust=(id:string,body:Record<string,unknown>)=>apiRequest<{data:AdminPublisherTrustData}>('/admin/publishers/'+id+'/trust',{token:getToken(),method:'POST',body:JSON.stringify(body)});
