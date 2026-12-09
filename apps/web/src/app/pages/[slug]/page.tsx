import type { Metadata } from 'next';
import { cookies } from 'next/headers';
import { notFound } from 'next/navigation';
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
  const title = `${page.name || page.title || 'Page'} | NOOR Islamic Cinema`;
  return {
    title,
    description: `Read ${page.name || page.title || 'this page'} from NOOR Islamic Cinema.`,
    alternates: { canonical: `/pages/${slug}` },
  };
}

export default async function StaticPolicyPage({ params }: PageProps) {
  const { slug } = await params;
  const page = await getPageData(slug);
  if (!page) notFound();

  return (
    <div className="min-h-screen pt-28 px-4 sm:px-6 lg:px-8 max-w-4xl mx-auto pb-24 text-gray-300">
      <h1 className="text-3xl sm:text-4xl font-extrabold text-white mb-6 tracking-tight drop-shadow-md">
        {page.name || page.title}
      </h1>
      {slug === 'faq' && page.faqs?.length ? (
        <div className="space-y-3">
          {page.faqs.map((faq) => (
            <details key={faq.id} className="group rounded-2xl border border-white/10 bg-[#0c1218] p-5 sm:p-6">
              <summary className="cursor-pointer list-none pr-8 text-base font-semibold text-white marker:hidden">
                {faq.question}
              </summary>
              <div className="prose prose-invert mt-4 max-w-none text-sm leading-relaxed text-gray-300" dangerouslySetInnerHTML={{ __html: faq.answer }} />
            </details>
          ))}
        </div>
      ) : slug === 'faq' ? (
        <div role="status" className="rounded-2xl border border-white/10 bg-[#0c1218] p-6 text-sm text-gray-300">
          {page.faqLoadFailed
            ? page.locale === 'bn'
              ? 'প্রায়শই জিজ্ঞাসিত প্রশ্নগুলো সাময়িকভাবে পাওয়া যাচ্ছে না। পরে আবার চেষ্টা করুন।'
              : 'Frequently asked questions are temporarily unavailable. Please try again later.'
            : page.locale === 'bn'
              ? 'এই মুহূর্তে কোনো প্রকাশিত প্রায়শই জিজ্ঞাসিত প্রশ্ন নেই।'
              : 'There are no published frequently asked questions at this time.'}
        </div>
      ) : (
        <div className="prose prose-invert max-w-none text-sm leading-relaxed bg-[#0c1218] border border-white/10 p-6 sm:p-10 rounded-3xl shadow-xl">
          <div dangerouslySetInnerHTML={{ __html: page.description || '' }} />
        </div>
      )}
    </div>
  );
}
