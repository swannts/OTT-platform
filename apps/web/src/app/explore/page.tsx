import React from 'react';
import Link from 'next/link';
import { cookies } from 'next/headers';
import { api } from '@/lib/api';
import { Film, Tv, Radio, Smile, Clock, BookOpen, Mic, Compass } from 'lucide-react';

export const revalidate = 60;

export default async function ExplorePage() {
  const cookieStore = await cookies();
  const locale = cookieStore.get('noor_locale')?.value === 'en' ? 'en' : 'bn';
  const isBn = locale === 'bn';

  const genres = await api.getGenres(undefined, locale).catch(() => []);

  const primaryDestinations = [
    { label: isBn ? 'সিনেমা ও প্রামাণ্যচিত্র' : 'Movies & Documentaries', href: '/movies', icon: Film, desc: isBn ? 'পূর্ণদৈর্ঘ্য সিনেমা ও প্রামাণ্যচিত্র' : 'Feature films and documentaries' },
    { label: isBn ? 'টিভি সিরিজ' : 'TV Shows & Series', href: '/tv-shows', icon: Tv, desc: isBn ? 'ধারাবাহিক ও ঐতিহাসিক সিরিজ' : 'Multi-episode series and drama' },
    { label: isBn ? 'লাইভ টিভি' : 'Live TV', href: '/live-tv', icon: Radio, desc: isBn ? 'সরাসরি সম্প্রচার ও চ্যানেল গাইড' : '24/7 live channels & schedule' },
    { label: isBn ? 'শিশু ও পরিবার' : 'Kids & Family', href: '/kids', icon: Smile, desc: isBn ? 'শিশুদের উপযোগী শিক্ষামূলক কনটেন্ট' : 'Family-safe and kids titles' },
    { label: isBn ? 'ওয়াজ ও বক্তৃতা' : 'Waz & Lectures', href: '/videos', icon: Mic, desc: isBn ? 'ইসলামিক আলোচনা ও শিক্ষামূলক ভিডিও' : 'Scholarly talks & educational videos' },
    { label: isBn ? 'আসন্ন মুক্তি' : 'Coming Soon', href: '/coming-soon', icon: Clock, desc: isBn ? 'শীঘ্রই আসছে এমন কনটেন্ট ও রিমাইন্ডার' : 'Upcoming premieres and reminders' },
    { label: isBn ? 'জার্নাল ও প্রবন্ধ' : 'Journal & Articles', href: '/blog', icon: BookOpen, desc: isBn ? 'বিশ্লেষণ, ইতিহাস ও প্রবন্ধ' : 'Editorial stories & articles' },
  ];

  return (
    <div className="min-h-screen pt-20 sm:pt-24 tihd-container pb-24 bg-[#090B0D]">
      <div className="mb-8 pb-5 border-b border-white/[0.08]">
        <h1 className="text-2xl sm:text-4xl font-bold text-[#F5F5F5] tracking-tight">
          {isBn ? 'অন্বেষণ করুন' : 'Explore tihd.tv'}
        </h1>
        <p className="text-xs sm:text-sm text-[#A7ADB8] mt-1.5">
          {isBn
            ? 'বিভাগ, ধরণ ও বিষয় অনুযায়ী আপনার পছন্দের কনটেন্ট খুঁজে নিন।'
            : 'Discover curated collections, live channels, kids programming, and genres.'}
        </p>
      </div>

      <section className="mb-10">
        <h2 className="text-lg sm:text-xl font-bold text-[#F5F5F5] mb-4">
          {isBn ? 'ক্যাটাগরি' : 'Categories'}
        </h2>
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3.5">
          {primaryDestinations.map((dest) => {
            const Icon = dest.icon;
            return (
              <Link
                key={dest.href}
                href={dest.href}
                className="group rounded-lg bg-[#171B20] hover:bg-[#20252C] border border-white/[0.08] hover:border-[#E5B45F]/40 p-5 flex items-start gap-3.5 transition-colors"
              >
                <div className="w-10 h-10 rounded-lg bg-[#101318] flex items-center justify-center flex-shrink-0 text-[#E5B45F]">
                  <Icon className="w-5 h-5" />
                </div>
                <div className="min-w-0">
                  <h3 className="text-sm sm:text-base font-semibold text-[#F5F5F5] group-hover:text-[#E5B45F]">
                    {dest.label}
                  </h3>
                  <p className="text-xs text-[#A7ADB8] mt-1 leading-relaxed">{dest.desc}</p>
                </div>
              </Link>
            );
          })}
        </div>
      </section>

      {genres.length > 0 && (
        <section>
          <h2 className="text-lg sm:text-xl font-bold text-[#F5F5F5] mb-4">
            {isBn ? 'জনরা অনুযায়ী ব্রাউজ করুন' : 'Browse by Genre'}
          </h2>
          <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-6 gap-3">
            {genres.map((genre) => {
              const name = isBn ? genre.name_bn || genre.name : genre.name_en || genre.name;
              return (
                <Link
                  key={genre.id}
                  href={`/movies?genre=${encodeURIComponent(String(genre.id))}`}
                  className="rounded-lg bg-[#171B20] hover:bg-[#20252C] border border-white/[0.08] hover:border-[#E5B45F]/40 p-4 flex flex-col items-center justify-center text-center gap-2 min-h-[96px] transition-colors"
                >
                  <Compass className="w-5 h-5 text-[#E5B45F]" />
                  <span className="text-xs sm:text-sm font-medium text-[#F5F5F5]">{name}</span>
                </Link>
              );
            })}
          </div>
        </section>
      )}
    </div>
  );
}
