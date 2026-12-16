'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { api } from '@/lib/api';
import type { MediaItem } from '@/types';
import { useAuth, useLanguage, useLocaleText } from '@/providers';
import { SafeImage, EmptyState, BrandLoader } from '@/components/ui';
import { Bell, BellRing, Calendar, Film } from 'lucide-react';

interface ComingSoonMedia extends MediaItem {
  release_date?: string;
  is_remind?: boolean;
}

export default function ComingSoonPage() {
  const tr = useLocaleText();
  const router = useRouter();
  const { user } = useAuth();
  const { locale } = useLanguage();
  const [items, setItems] = useState<ComingSoonMedia[]>([]);
  const [loading, setLoading] = useState(true);
  const [remindedIds, setRemindedIds] = useState<Record<string, boolean>>({});
  const [busyId, setBusyId] = useState<string | null>(null);

  useEffect(() => {
    let active = true;
    api
      .getComingSoon({ per_page: 24 }, undefined, locale)
      .then((list) => {
        if (!active) return;
        const typed = list as ComingSoonMedia[];
        setItems(typed);
        const initialReminders: Record<string, boolean> = {};
        typed.forEach((item) => {
          if (item.is_remind) initialReminders[String(item.id)] = true;
        });
        setRemindedIds(initialReminders);
      })
      .catch(() => {
        if (active) setItems([]);
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [locale]);

  const handleToggleReminder = async (item: ComingSoonMedia) => {
    if (!user) {
      router.push('/login?redirect=/coming-soon');
      return;
    }
    const idKey = String(item.id);
    if (busyId === idKey) return;
    setBusyId(idKey);
    const currentlyReminded = Boolean(remindedIds[idKey]);
    try {
      if (currentlyReminded) {
        await api.deleteReminder(item.id);
        setRemindedIds((prev) => ({ ...prev, [idKey]: false }));
      } else {
        await api.saveReminder(item.id, true, item.release_date);
        setRemindedIds((prev) => ({ ...prev, [idKey]: true }));
      }
    } catch {
      // Preserve current reminder state
    } finally {
      setBusyId(null);
    }
  };

  return (
    <div className="min-h-screen pt-20 sm:pt-24 tihd-container pb-24 bg-[#090B0D]">
      <div className="mb-8 pb-5 border-b border-white/[0.08]">
        <h1 className="text-2xl sm:text-4xl font-bold text-[#F5F5F5] tracking-tight">
          {tr('Coming Soon')}
        </h1>
        <p className="text-xs sm:text-sm text-[#A7ADB8] mt-1">
          {tr('Upcoming releases and scheduled premieres on tihd.tv')}
        </p>
      </div>

      {loading ? (
        <BrandLoader label={tr('Loading upcoming releases...')} />
      ) : items.length === 0 ? (
        <EmptyState
          icon={<Calendar className="w-10 h-10 text-[#777F89]" />}
          title={tr('No upcoming titles scheduled')}
          description={tr('Check back later for upcoming movies and series.')}
        />
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 sm:gap-5">
          {items.map((item) => {
            const title = locale === 'bn' ? item.name_bn || item.name : item.name_en || item.name;
            const desc = locale === 'bn' ? item.description_bn || item.description : item.description_en || item.description;
            const img = item.banner_image || item.thumbnail_image || item.poster_image || '';
            const isReminded = Boolean(remindedIds[String(item.id)]);
            const detailHref = item.type === 'tvshow' ? `/tv-shows/${item.id}` : `/movies/${item.id}`;

            return (
              <div
                key={item.id}
                className="rounded-xl overflow-hidden bg-[#171B20] border border-white/[0.08] flex flex-col justify-between"
              >
                <div>
                  <Link href={detailHref} className="block relative aspect-video bg-[#101318] overflow-hidden">
                    {img ? (
                      <SafeImage src={img} alt={title || ''} className="w-full h-full object-cover" />
                    ) : (
                      <div className="w-full h-full flex items-center justify-center text-[#777F89]">
                        <Film className="w-8 h-8" />
                      </div>
                    )}
                    {item.release_date && (
                      <span className="absolute top-2.5 left-2.5 px-2.5 py-1 rounded bg-[#090B0D]/85 border border-white/15 text-[11px] font-semibold text-[#E5B45F]">
                        {item.release_date}
                      </span>
                    )}
                  </Link>
                  <div className="p-4 space-y-2">
                    <Link href={detailHref} className="block">
                      <h2 className="text-base font-bold text-[#F5F5F5] hover:text-[#E5B45F] truncate">{title}</h2>
                    </Link>
                    {desc && <p className="text-xs text-[#A7ADB8] line-clamp-2 leading-relaxed">{desc}</p>}
                  </div>
                </div>

                <div className="px-4 pb-4">
                  <button
                    type="button"
                    onClick={() => handleToggleReminder(item)}
                    disabled={busyId === String(item.id)}
                    className={`w-full h-10 rounded-lg text-xs font-semibold inline-flex items-center justify-center gap-2 transition-colors cursor-pointer ${
                      isReminded
                        ? 'bg-[#20252C] border border-[#E5B45F]/50 text-[#E5B45F]'
                        : 'bg-[#E5B45F] hover:bg-[#F2C778] text-[#090B0D]'
                    }`}
                  >
                    {isReminded ? <BellRing className="w-4 h-4" /> : <Bell className="w-4 h-4" />}
                    <span>{isReminded ? tr('Reminder Set') : tr('Remind Me')}</span>
                  </button>
                </div>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}
