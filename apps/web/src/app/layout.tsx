import type { Metadata } from 'next';
import Script from 'next/script';
import { Inter, Noto_Sans_Bengali } from 'next/font/google';
import './globals.css';
import { AuthProvider, StoreProvider, LanguageProvider, ThemeProvider, RuntimeErrorGuard } from '@/providers';
import Navbar from '@/components/layout/Navbar';
import MobileBottomNav from '@/components/layout/MobileBottomNav';
import Footer from '@/components/layout/Footer';
import NavigationProgress from '@/components/layout/NavigationProgress';
import VisitorAnalyticsTracker from '@/components/layout/VisitorAnalyticsTracker';
import AnalyticsConsentBanner from '@/components/layout/AnalyticsConsentBanner';
import { api } from '@/lib/api';
import { getSiteMeta } from '@/server/site-meta';

const inter = Inter({
  subsets: ['latin'],
  variable: '--font-sans',
  display: 'swap',
});

const notoBengali = Noto_Sans_Bengali({
  subsets: ['bengali'],
  weight: ['400', '500', '600', '700'],
  variable: '--font-bn',
  display: 'swap',
});

export async function generateMetadata(): Promise<Metadata> {
  const brandName = process.env.NEXT_PUBLIC_APP_NAME || 'tihd.tv';
  let title = `${brandName} - Islamic Video Streaming & Live TV`;
  let description =
    'Stream exclusive Islamic series, documentaries, live sacred broadcasts from Makkah and Madinah, and spiritual lectures.';
  let keywords: string[] = [
    'Islamic movie',
    'Halal cinema',
    'Makkah live TV',
    'Madinah live TV',
    'Islamic streaming',
    brandName,
  ];
  let imageUrl: string | undefined;
  let canonicalUrl: string | undefined;
  let googleVerification: string | undefined;

  try {
    const seo = await api.getSeoSettings();
    if (seo) {
      if (seo.meta_title) {
        title = seo.meta_title === 'NOOR - Islamic Video Streaming & Live TV'
          ? `${brandName} - Islamic Video Streaming & Live TV`
          : seo.meta_title;
      }
      if (seo.meta_description) {
        description = seo.meta_description.replace(/NOOR Islamic Cinema/g, brandName);
      }
      if (Array.isArray(seo.meta_keywords)) {
        keywords = seo.meta_keywords.map((k) => (k === 'NOOR Cinema' ? brandName : k));
      } else if (typeof seo.meta_keywords === 'string' && seo.meta_keywords.trim()) {
        keywords = seo.meta_keywords
          .split(',')
          .map((k) => k.trim())
          .filter(Boolean);
      }
      if (seo.seo_image) imageUrl = seo.seo_image;
      if (seo.canonical_url && seo.canonical_url !== 'https://noorcinema.com') {
        canonicalUrl = seo.canonical_url;
      }
      if (seo.google_site_verification) googleVerification = seo.google_site_verification;
    }
  } catch {
    // Graceful fallback to default brand tokens if API is unreachable
  }

  const metadataBaseUrl =
    process.env.NEXT_PUBLIC_SITE_URL ||
    (process.env.VERCEL_PROJECT_PRODUCTION_URL ? `https://${process.env.VERCEL_PROJECT_PRODUCTION_URL}` : '') ||
    (process.env.VERCEL_URL ? `https://${process.env.VERCEL_URL}` : '') ||
    'https://ott-showcase.vercel.app';
  const resolvedImageUrl = imageUrl && imageUrl !== '/branding/tihd-monogram.png' ? imageUrl : '/branding/tihd-og.png';
  const ogImages = [{ url: resolvedImageUrl, width: 1200, height: 630, alt: brandName }];

  return {
    metadataBase: new URL(metadataBaseUrl),
    title,
    description,
    keywords,
    openGraph: {
      title,
      description,
      images: ogImages,
      ...(canonicalUrl ? { url: canonicalUrl } : {}),
    },
    twitter: {
      card: 'summary_large_image',
      title,
      description,
      images: [resolvedImageUrl],
    },
    alternates: {
      ...(canonicalUrl ? { canonical: canonicalUrl } : {}),
    },
    verification: {
      ...(googleVerification ? { google: googleVerification } : {}),
    },
  };
}

export default async function RootLayout({
  children,
}: Readonly<{
  children: React.ReactNode;
}>) {
  const siteMeta = await getSiteMeta().catch(() => ({ siteName: 'tihd.tv', siteUrl: '', siteDescription: '', cmsPages: [] }));
  return (
    <html lang="bn" suppressHydrationWarning className={`dark ${inter.variable} ${notoBengali.variable}`}>
      <body suppressHydrationWarning className="bg-[#090B0D] text-[#F5F5F5] font-sans min-h-screen flex flex-col antialiased selection:bg-[#E5B45F]/30 selection:text-[#E5B45F]">
        <RuntimeErrorGuard>
          <ThemeProvider>
            <StoreProvider>
              <AuthProvider>
                <LanguageProvider>
                  <NavigationProgress />
                  <VisitorAnalyticsTracker />
                  <AnalyticsConsentBanner />
                  <Navbar />
                  <main className="flex-1 pb-4 lg:pb-6">
                    {children}
                  </main>
                  <Footer cmsPages={siteMeta.cmsPages} siteName={siteMeta.siteName} />
                  <MobileBottomNav />
                </LanguageProvider>
              </AuthProvider>
            </StoreProvider>
          </ThemeProvider>
        </RuntimeErrorGuard>
        <Script
          id="tihd-theme-init"
          strategy="beforeInteractive"
          dangerouslySetInnerHTML={{
            __html: `
              (function() {
                try {
                  var m = window.localStorage.getItem('tihd_theme_mode');
                  if (m !== 'light' && m !== 'dark' && m !== 'system') m = 'system';
                  var resolved = m === 'system'
                    ? (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
                    : m;
                  var root = document.documentElement;
                  root.classList.remove('light', 'dark');
                  root.classList.add(resolved);
                  root.style.colorScheme = resolved;
                } catch (e) {}
              })();
            `,
          }}
        />
        <Script
          id="ignore-harmless-media-aborts"
          strategy="beforeInteractive"
          dangerouslySetInnerHTML={{
            __html: `
              (function() {
                if (typeof window === 'undefined') return;
                function isHarmless(r) {
                  if (!r) return false;
                  var m = typeof r === 'string' ? r : (r && r.message) || String(r);
                  var l = m.toLowerCase();
                  return l.indexOf('provider destroyed') !== -1 ||
                         l.indexOf('interrupted by a call to pause') !== -1 ||
                         l.indexOf('interrupted by a new load request') !== -1 ||
                         l.indexOf('the play() request was interrupted') !== -1 ||
                         l.indexOf('the play() request was canceled') !== -1 ||
                         l.indexOf('the fetching process for the media resource was aborted') !== -1 ||
                         l.indexOf('aborterror') !== -1;
                }
                var origAdd = window.addEventListener;
                window.addEventListener = function(t, l, o) {
                  if (t === 'unhandledrejection' && typeof l === 'function') {
                    var wrapped = function(e) {
                      if (isHarmless(e && e.reason)) {
                        if (e.preventDefault) e.preventDefault();
                        if (e.stopImmediatePropagation) e.stopImmediatePropagation();
                        return;
                      }
                      return l.apply(this, arguments);
                    };
                    return origAdd.call(this, t, wrapped, o);
                  }
                  if (t === 'error' && typeof l === 'function') {
                    var wrappedErr = function(e) {
                      if (isHarmless(e && (e.error || e.message))) {
                        if (e.preventDefault) e.preventDefault();
                        if (e.stopImmediatePropagation) e.stopImmediatePropagation();
                        return;
                      }
                      return l.apply(this, arguments);
                    };
                    return origAdd.call(this, t, wrappedErr, o);
                  }
                  return origAdd.apply(this, arguments);
                };
                origAdd.call(window, 'unhandledrejection', function(e) {
                  if (isHarmless(e && e.reason)) {
                    if (e.preventDefault) e.preventDefault();
                    if (e.stopImmediatePropagation) e.stopImmediatePropagation();
                  }
                }, true);
              })();
            `,
          }}
        />
      </body>
    </html>
  );
}
