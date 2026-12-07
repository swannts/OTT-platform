'use client';

import React, { useEffect, useState } from 'react';
import Link from 'next/link';
import { useParams, useRouter } from 'next/navigation';
import { api } from '@/lib/api';
import { useAuth } from '@/context/AuthContext';
import { Spinner } from '@/components/ui';
import { useLocaleText } from '@/providers';
import { formatBdt } from '@/lib/format-currency';
import { ArrowLeft, Lock, ShieldCheck, Sparkles } from 'lucide-react';

interface PpvPriceCalculation {
  price: number;
  total_amount: number;
  discount?: number;
  currency?: string;
}

export default function RentPayPerViewPage() {
  const tr = useLocaleText();
  const params = useParams();
  const router = useRouter();
  const { user, isLoading: authLoading } = useAuth();

  const contentType = String(params?.type || 'movie');
  const contentId = String(params?.id || '');

  const [calculation, setCalculation] = useState<PpvPriceCalculation | null>(null);
  const [couponCode, setCouponCode] = useState('');
  const [appliedCoupon, setAppliedCoupon] = useState('');
  const [isLoading, setIsLoading] = useState(true);
  const [isProcessing, setIsProcessing] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    if (authLoading) return;
    if (!user) {
      router.replace(`/login?redirect=/rent/${encodeURIComponent(contentType)}/${encodeURIComponent(contentId)}`);
      return;
    }

    let cancelled = false;
    async function loadPrice() {
      setIsLoading(true);
      setError(null);
      try {
        const res = await api.calculatePayPerViewPrice(contentId, contentType, appliedCoupon || undefined);
        if (!cancelled) {
          setCalculation(res);
        }
      } catch (err: unknown) {
        if (!cancelled) {
          setError(err instanceof Error ? err.message : tr('Unable to calculate rental price.'));
        }
      } finally {
        if (!cancelled) {
          setIsLoading(false);
        }
      }
    }

    if (contentId) {
      loadPrice();
    }

    return () => {
      cancelled = true;
    };
  }, [authLoading, user, contentId, contentType, appliedCoupon, router, tr]);

  const handleCheckout = async () => {
    if (!user) {
      router.push(`/login?redirect=/rent/${encodeURIComponent(contentType)}/${encodeURIComponent(contentId)}`);
      return;
    }

    setIsProcessing(true);
    setError(null);
    try {
      const res = await api.processPayPerViewPayment({
        movie_id: contentId,
        type: contentType,
        payment_method: 'sslcommerz',
        redirect_url: `${window.location.origin}/payment-success`,
      });

      if (res.redirect_url) {
        window.location.href = res.redirect_url;
        return;
      }

      if (res.is_free) {
        router.push(`/watch/${encodeURIComponent(contentType)}/${encodeURIComponent(contentId)}`);
        return;
      }

      setError(tr('SSLCOMMERZ checkout URL was not returned. Please try again.'));
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : tr('Payment initiation failed. Please try again.'));
    } finally {
      setIsProcessing(false);
    }
  };

  if (authLoading || isLoading) {
    return (
      <div className="min-h-screen pt-36 text-center text-white">
        <Spinner size="lg" label={tr('Loading Pay-Per-View checkout...')} />
      </div>
    );
  }

  return (
    <div className="min-h-screen bg-[#07080b] pt-28 pb-20 px-4">
      <div className="max-w-xl mx-auto space-y-6">
        <Link
          href={`/watch/${encodeURIComponent(contentType)}/${encodeURIComponent(contentId)}`}
          className="inline-flex items-center space-x-2 text-gray-400 hover:text-white text-xs font-semibold"
        >
          <ArrowLeft className="w-4 h-4" />
          <span>{tr('Back to Title')}</span>
        </Link>

        <div className="glass-card p-6 sm:p-8 rounded-2xl border border-[#E5B869]/30 space-y-6">
          <div className="flex items-center space-x-3">
            <div className="w-11 h-11 rounded-xl bg-[#E5B869]/15 border border-[#E5B869]/30 flex items-center justify-center text-[#E5B869]">
              <Lock className="w-5 h-5" />
            </div>
            <div>
              <h1 className="text-xl font-black text-white">{tr('Pay-Per-View Checkout')}</h1>
              <p className="text-xs text-gray-400">{tr('Secure BDT payment via SSLCOMMERZ (bKash, Nagad, Cards)')}</p>
            </div>
          </div>

          {error && (
            <div className="p-3 rounded-xl bg-red-500/10 border border-red-500/30 text-xs text-red-300">
              {error}
            </div>
          )}

          {calculation && (
            <div className="space-y-3 bg-white/[0.03] border border-white/10 rounded-xl p-4 text-sm">
              <div className="flex justify-between text-gray-300">
                <span>{tr('Title Price')}</span>
                <span>{formatBdt(calculation.price ?? calculation.total_amount)}</span>
              </div>
              {Number(calculation.discount || 0) > 0 && (
                <div className="flex justify-between text-emerald-400">
                  <span>{tr('Discount')}</span>
                  <span>-{formatBdt(Number(calculation.discount))}</span>
                </div>
              )}
              <div className="border-t border-white/10 pt-3 flex justify-between text-white font-bold text-base">
                <span>{tr('Total Payable')}</span>
                <span className="text-[#E5B869]">{formatBdt(calculation.total_amount)}</span>
              </div>
            </div>
          )}

          <div className="flex gap-2">
            <input
              type="text"
              value={couponCode}
              onChange={(e) => setCouponCode(e.target.value)}
              placeholder={tr('Coupon code (optional)')}
              className="flex-1 bg-white/5 border border-white/10 rounded-xl px-3.5 py-2.5 text-sm text-white placeholder-gray-500 focus:outline-none focus:border-[#E5B869]/50"
            />
            <button
              type="button"
              onClick={() => setAppliedCoupon(couponCode.trim())}
              className="px-4 py-2.5 rounded-xl bg-white/10 hover:bg-white/15 text-xs font-bold text-white transition"
            >
              {tr('Apply')}
            </button>
          </div>

          <button
            type="button"
            disabled={isProcessing || !calculation}
            onClick={handleCheckout}
            className="w-full inline-flex items-center justify-center space-x-2 bg-gradient-to-r from-[#E5B869] to-[#d4a048] hover:from-[#f0c57d] hover:to-[#e5b869] disabled:opacity-50 text-black font-extrabold text-sm py-3.5 px-6 rounded-xl shadow-lg shadow-[#E5B869]/25 transition cursor-pointer"
          >
            <Sparkles className="w-4 h-4 fill-black" />
            <span>{isProcessing ? tr('Redirecting to SSLCOMMERZ...') : tr('Pay with SSLCOMMERZ')}</span>
          </button>

          <div className="flex items-center justify-center space-x-2 text-xs text-gray-400">
            <ShieldCheck className="w-4 h-4 text-emerald-400" />
            <span>{tr('Verified by SSLCOMMERZ Bangladesh')}</span>
          </div>
        </div>
      </div>
    </div>
  );
}
