import type { Metadata } from 'next';
import Link from 'next/link';
import { cookies } from 'next/headers';
import { notFound } from 'next/navigation';
import { getBrandName } from '@/config/env';
import { api } from '@/lib/api';

export const revalidate = 300;

interface PageProps {
  params: Promise<{ slug: string }>;
}

interface StaticPageData {
  locale?: 'en' | 'bn';
  name?: string;
  title?: string;
  description?: string;
  faqs?: Array<{ id: string; question: string; answer: string }>;
  faqLoadFailed?: boolean;
}

async function getPageData(slug: string): Promise<StaticPageData | null> {
  const locale = (await cookies()).get('noor_locale')?.value === 'en' ? 'en' : 'bn';
  try {
    const data = await api.getPage(slug, locale);
    if (data && (data.name || data.title)) {
      const name = locale === 'bn' && typeof data.name_bn === 'string' && data.name_bn.trim() ? data.name_bn : data.name;
      const description = locale === 'bn' && typeof data.description_bn === 'string' && data.description_bn.trim()
        ? data.description_bn
        : data.description;
      let faqs: StaticPageData['faqs'] = [];
      let faqLoadFailed = false;
      if (slug === 'faq') {
        try { faqs = await api.getFaqs(locale); } catch (faqError) {
          faqLoadFailed = true;
          console.error('Failed to fetch published FAQs on server:', faqError);
        }
      }
      return {
        locale,
        name: typeof name === 'string' ? name : undefined,
        title: typeof data.title === 'string' ? data.title : undefined,
        description: typeof description === 'string' ? description : (typeof data.content === 'string' ? data.content : undefined),
        faqs,
        faqLoadFailed,
      };
    }
  } catch (error) {
    console.error(`Failed to fetch page ${slug} on server:`, error);
  }
  return null;
}

export async function generateMetadata({ params }: PageProps): Promise<Metadata> {
  const { slug } = await params;
  const page = await getPageData(slug);
  if (!page) notFound();
  const brandName = getBrandName();
  const pageLabel = page.name || page.title || 'Page';
  const title = brandName ? `${pageLabel} | ${brandName}` : pageLabel;
  return {
    title,
    description: brandName
      ? `Read ${page.name || page.title || 'this page'} from ${brandName}.`
      : `Read ${page.name || page.title || 'this page'}.`,
    alternates: { canonical: `/pages/${slug}` },
  };
}

export default async function StaticPolicyPage({ params }: PageProps) {
  const { slug } = await params;
  const page = await getPageData(slug);
  if (!page) notFound();
  const brandName = getBrandName();

  const navLinks = [
    {
      slug: 'about-us',
      label: page.locale === 'bn'
        ? (brandName ? `${brandName} সম্পর্কে` : 'আমাদের সম্পর্কে')
        : (brandName ? `About ${brandName}` : 'About Us'),
    },
    { slug: 'terms-of-service', label: page.locale === 'bn' ? 'সেবার শর্তাবলি' : 'Terms of Service' },
    { slug: 'privacy-policy', label: page.locale === 'bn' ? 'গোপনীয়তা নীতি' : 'Privacy Policy' },
    { slug: 'refund-policy', label: page.locale === 'bn' ? 'রিফান্ড নীতিমালা' : 'Refund Policy' },
    { slug: 'help-center', label: page.locale === 'bn' ? 'সহায়তা কেন্দ্র' : 'Help Center' },
    { slug: 'faq', label: page.locale === 'bn' ? 'সচরাচর জিজ্ঞাসিত প্রশ্ন' : 'FAQ' },
  ];

  return (
    <div className="min-h-screen pt-20 sm:pt-24 tihd-container pb-24 bg-[#090B0D] text-[#A7ADB8]">
      <div className="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-10">
        {/* Sidebar Navigation */}
        <aside className="lg:col-span-3">
          <div className="lg:sticky lg:top-24 rounded-xl border border-white/[0.08] bg-[#101318] p-4 space-y-1">
            <p className="px-3 py-2 text-[11px] font-bold uppercase tracking-[0.14em] text-[#777F89]">
              {page.locale === 'bn' ? 'তথ্য ও নীতিমালা' : 'Legal & Help'}
            </p>
            {navLinks.map((item) => {
              const active = item.slug === slug;
              return (
                <Link
                  key={item.slug}
                  href={`/pages/${item.slug}`}
                  className={`block rounded-lg px-3 py-2.5 text-sm font-medium transition-colors ${
                    active
                      ? 'bg-[#E5B45F]/15 text-[#E5B45F] border border-[#E5B45F]/35 font-semibold'
                      : 'text-[#A7ADB8] hover:text-[#F5F5F5] hover:bg-[#171B20]'
                  }`}
                >
                  {item.label}
                </Link>
              );
            })}
          </div>
        </aside>

        {/* Main Content */}
        <div className="lg:col-span-9">
          <div className="mb-6 space-y-2 border-b border-white/[0.08] pb-6">
            <p className="text-[11px] font-bold uppercase tracking-[0.16em] text-[#E5B45F]">
              {brandName ? `${brandName} · ` : ''}{page.locale === 'bn' ? 'আপডেট: ডিসেম্বর ২০২৬' : 'Last updated: December 2026'}
            </p>
            <h1 className="text-3xl sm:text-4xl font-bold text-[#F5F5F5] tracking-tight">
              {page.name || page.title}
            </h1>
          </div>

          {slug === 'faq' && page.faqs?.length ? (
            <div className="space-y-3">
              {page.faqs.map((faq) => (
                <details key={faq.id} className="group rounded-xl border border-white/[0.08] bg-[#101318] p-5 sm:p-6 open:border-[#E5B45F]/40 transition-colors">
                  <summary className="cursor-pointer list-none flex items-center justify-between gap-4 text-base font-semibold text-[#F5F5F5] marker:hidden">
                    <span>{faq.question}</span>
                    <span className="text-[#E5B45F] text-lg leading-none group-open:rotate-45 transition-transform">+</span>
                  </summary>
                  <div className="mt-4 text-sm leading-7 text-[#A7ADB8] [&_p]:mb-2" dangerouslySetInnerHTML={{ __html: faq.answer }} />
                </details>
              ))}
            </div>
          ) : slug === 'faq' ? (
            <div role="status" className="rounded-xl border border-white/[0.08] bg-[#101318] p-6 text-sm text-[#A7ADB8]">
              {page.faqLoadFailed
                ? page.locale === 'bn'
                  ? 'প্রায়শই জিজ্ঞাসিত প্রশ্নগুলো সাময়িকভাবে পাওয়া যাচ্ছে না। পরে আবার চেষ্টা করুন।'
                  : 'Frequently asked questions are temporarily unavailable. Please try again later.'
                : page.locale === 'bn'
                  ? 'এই মুহূর্তে কোনো প্রকাশিত প্রায়শই জিজ্ঞাসিত প্রশ্ন নেই।'
                  : 'There are no published frequently asked questions at this time.'}
            </div>
          ) : (
            <article className="rounded-xl border border-white/[0.08] bg-[#101318] p-6 sm:p-10 text-sm sm:text-[15px] leading-7 text-[#A7ADB8] [&_h2]:text-lg sm:[&_h2]:text-xl [&_h2]:font-bold [&_h2]:text-[#F5F5F5] [&_h2]:mt-7 [&_h2:first-child]:mt-0 [&_h2]:mb-3 [&_p]:mb-4 [&_ul]:list-disc [&_ul]:pl-5 [&_ul]:space-y-2 [&_ul]:mb-5 [&_li]:text-[#A7ADB8] [&_strong]:text-[#F5F5F5]">
              <div dangerouslySetInnerHTML={{ __html: page.description || '' }} />
            </article>
          )}
        </div>
      </div>
    </div>
  );
}
