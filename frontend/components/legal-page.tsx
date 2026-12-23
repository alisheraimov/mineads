import Link from "next/link";
import { BrandLogo } from "@/components/brand-logo";
import { ThemeSwitch } from "@/components/ui/theme-switch";
import { legalContent } from "@/lib/legal-content";

export const legalLinks = [
  { href: "/terms", label: "Terms of Service", key: "terms" },
  { href: "/privacy", label: "Privacy Policy", key: "privacy" },
  { href: "/rules", label: "Advertising & Server Rules", key: "advertising-and-server-rules" },
];

export function LegalLinks() {
  return <>{legalLinks.map(link => <Link key={link.href} href={link.href} className="hover:text-foreground">{link.label}</Link>)}</>;
}

export function SiteFooter() {
  return <footer className="flex flex-wrap items-center justify-between gap-4 border-t border-border px-6 py-6 text-sm text-muted-foreground sm:px-8">
    <span>© 2026 VoxelAds</span><nav aria-label="Legal documents" className="flex flex-wrap gap-x-6 gap-y-2"><LegalLinks /></nav>
  </footer>;
}

export function LegalPage({ title, documentKey }: { title: string; documentKey: string }) {
  const content = legalContent[documentKey];
  const sections = Array.from(content.matchAll(/<h2 id="([a-z0-9-]+)">([^<]+)<\/h2>/g));
  const body = content.replace(/^<p>Effective [^<]+<\/p>\s*/, "");
  return <div className="flex min-h-screen flex-col bg-background">
    <header className="flex h-[88px] items-center justify-between border-b border-border px-6 sm:px-8">
      <BrandLogo /><div className="flex items-center gap-3"><ThemeSwitch /><Link href="/" className="text-sm font-medium">Back to website</Link></div>
    </header>
    <main className="mx-auto w-full max-w-6xl flex-1 px-6 py-12 sm:py-16">
      <div className="border-b border-border pb-8"><p className="text-sm text-muted-foreground">VoxelAds documents</p>
        <h1 className="mt-3 text-4xl font-semibold tracking-tight sm:text-5xl">{title}</h1>
        {body !== content && <p className="mt-3 text-sm text-muted-foreground">Effective December 23, 2026</p>}
      </div>
      <div className="grid gap-10 pt-8 lg:grid-cols-[220px_minmax(0,1fr)] lg:gap-14">
        <aside className="space-y-6 text-sm text-muted-foreground">
          <nav aria-label="Documents" className="flex flex-col gap-3"><span className="font-semibold text-foreground">Documents</span><LegalLinks /></nav>
          {sections.length > 0 && <nav aria-label="On this page" className="flex flex-col gap-3"><span className="font-semibold text-foreground">On this page</span>
            {sections.map(([, id, name]) => <a key={id} href={`#${id}`} className="hover:text-foreground">{name.replace(/&amp;/g, "&")}</a>)}
          </nav>}
        </aside>
        <article className="legal-copy min-w-0" dangerouslySetInnerHTML={{ __html: body }} />
      </div>
    </main><SiteFooter />
  </div>;
}
