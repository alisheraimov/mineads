import { notFound } from "next/navigation";
import { LegalPage, legalLinks } from "@/components/legal-page";

export function generateStaticParams() {
  return legalLinks.map(link => ({ document: link.href.slice(1) }));
}

export async function generateMetadata({ params }: { params: Promise<{ document: string }> }) {
  const { document } = await params;
  const link = legalLinks.find(item => item.href === `/${document}`);
  return { title: link ? `${link.label} | VoxelAds` : "VoxelAds" };
}

export default async function DocumentPage({ params }: { params: Promise<{ document: string }> }) {
  const { document } = await params;
  const link = legalLinks.find(item => item.href === `/${document}`);
  if (!link) notFound();
  return <LegalPage title={link.label} documentKey={link.key} />;
}
