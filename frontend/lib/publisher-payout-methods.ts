import { apiRequest, getToken } from "@/lib/auth";

export const methodTypes = ["wise", "visa_direct", "western_union", "bank_transfer"] as const;
export type MethodType = typeof methodTypes[number];
export const methodLabels: Record<MethodType, string> = { wise: "Wise", visa_direct: "Visa Direct", western_union: "Western Union", bank_transfer: "Bank transfer" };
export type MethodDetails = Record<string, string>;
export type PayoutMethod = {
  id: number; method: MethodType; beneficiary_name: string; country_code: string; display_hint: string;
  status: "active" | "invalid"; version: number; review_note: string | null; verified_at: string | null;
  publisher_name?: string;
};
export type MethodOptions = { countries: string[]; methods: MethodType[]; visa_collection_url: string | null; visa_countries: string[] };
export function countryName(code: string) {
  return new Intl.DisplayNames(["en"], { type: "region" }).of(code) ?? code;
}
export const getMyPayoutMethod = (signal?: AbortSignal) => apiRequest<{ data: PayoutMethod | null; options: MethodOptions }>("/publisher/payout-method", { token: getToken(), signal });
export const getMyMethodDetails = () => apiRequest<{ details: MethodDetails }>("/publisher/payout-method/details", { token: getToken() });
export const saveMyPayoutMethod = (body: object) => apiRequest<{ data: PayoutMethod; message: string }>("/publisher/payout-method", { token: getToken(), method: "PUT", body: JSON.stringify(body) });
export function getMethodReviews(page: number, status: string, signal?: AbortSignal) {
  const query = new URLSearchParams({ page: String(page), ...(status === "all" ? {} : { status }) });
  return apiRequest<{ data: PayoutMethod[]; can_manage: boolean; pagination: { page: number; last_page: number; total: number } }>(`/admin/finance/payout-methods?${query}`, { token: getToken(), signal });
}
export const getAdminMethodDetails = (id: number) => apiRequest<{ data: PayoutMethod; details: MethodDetails }>(`/admin/finance/payout-methods/${id}/details`, { token: getToken() });
export type PayoutDestination = { method: MethodType; beneficiary_name: string; country_code: string; details: MethodDetails };
export const getPayoutDestination = (id: number) => apiRequest<{ destination: PayoutDestination }>(`/admin/finance/payouts/${id}/destination`, { token: getToken() });
