import { apiRequest, getToken, ApiError } from "@/lib/auth";

export type PaymentStatus = "pending" | "approved" | "rejected";
export const paymentStatuses: PaymentStatus[] = ["pending", "approved", "rejected"];
export type AdvertiserPayment = {
  id: number;
  bank_reference: string;
  submitted_amount_micros: number;
  received_amount_micros: number | null;
  status: PaymentStatus;
  review_note: string | null;
  reviewer_name: string | null;
  reviewed_at: string | null;
  created_at: string;
  advertiser?: { id: number | null; name: string };
};
type Pagination = { page: number; last_page: number; total: number };
type BankDetails = { beneficiary: string; bank_name: string; account: string; swift: string; address: string | null; instructions: string | null };
export type PaymentHistory = {
  data: AdvertiserPayment[];
  bank: { available: boolean; details: BankDetails | null };
  payment_reference: string;
  pagination: Pagination;
};

export function getAdvertiserPayments(page: number, signal?: AbortSignal) {
  return apiRequest<PaymentHistory>(`/advertiser/payments?page=${page}`, { token: getToken(), signal });
}
export function submitAdvertiserPayment(body: FormData) {
  return apiRequest<{ data: AdvertiserPayment; message: string }>("/advertiser/payments", { token: getToken(), method: "POST", body });
}
export function getPaymentReviews(page: number, status: string, signal?: AbortSignal) {
  const query = new URLSearchParams({ page: String(page), ...(status === "all" ? {} : { status }) });
  return apiRequest<{ data: AdvertiserPayment[]; can_manage: boolean; pagination: Pagination; totals: Record<PaymentStatus, { count: number; amount_micros: number }> }>("/admin/finance/advertiser-payments?" + query, { token: getToken(), signal });
}
export function getPendingPaymentCount(signal?: AbortSignal) {
  return apiRequest<{ count: number }>("/admin/finance/advertiser-payments/pending-count", { token: getToken(), signal });
}
export function reviewAdvertiserPayment(id: number, body: { action: "approved" | "rejected"; received_amount?: string; note?: string }) {
  return apiRequest<{ message: string }>(`/admin/finance/advertiser-payments/${id}/review`, { token: getToken(), method: "POST", body: JSON.stringify(body) });
}
export async function downloadPaymentReceipt(id: number) {
  const response = await fetch(`${process.env.NEXT_PUBLIC_API_URL ?? "http://localhost:8000/api"}/admin/finance/advertiser-payments/${id}/receipt`, {
    headers: { Accept: "application/octet-stream", Authorization: `Bearer ${getToken()}` },
  });
  if (!response.ok) throw new ApiError("Unable to download receipt.", response.status);
  const receipt = await response.blob();
  const url = URL.createObjectURL(receipt);
  const link = document.createElement("a");
  link.href = url;
  const extension = receipt.type === "application/pdf" ? "pdf" : receipt.type === "image/png" ? "png" : "jpg";
  link.download = `payment-${id}.${extension}`;
  document.body.appendChild(link);
  link.click();
  link.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
