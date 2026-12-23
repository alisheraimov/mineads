import { notFound } from "next/navigation";
import { LegalPage } from "@/components/legal-page";

export default async function GuidePage({ params }: { params: Promise<{ audience: string }> }) {
  const { audience } = await params;
  if (audience !== "advertisers" && audience !== "publishers") notFound();
  const advertiser = audience === "advertisers";
  return <LegalPage title={advertiser ? "Advertiser Quick Start" : "Publisher Quick Start"} documentKey={advertiser ? "advertiser-guide" : "publisher-guide"} />;
}
