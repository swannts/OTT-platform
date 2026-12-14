'use client';

import React, { useEffect, useRef, useState, Suspense } from 'react';
import { useSearchParams } from 'next/navigation';
import Link from 'next/link';
import { api } from '@/lib/api';
import { useAuth } from '@/context/AuthContext';
import { Spinner } from '@/components/ui';
import { CheckCircle2, Crown, Sparkles, ArrowRight, Film, Clock, AlertTriangle } from 'lucide-react';
import { useLocaleText } from '@/providers';
import { trackVisitorEvent } from '@/lib/visitor-analytics';
import { formatBdt } from '@/lib/format-currency';

type ConfirmationKind = 'subscription' | 'trial' | 'free' | 'ppv';

interface ConfirmedOrder {
  kind: ConfirmationKind;
  planName?: string;
  trialDays?: string;
  tranId?: string;
  amountMinor?: number;
  currency?: string;
  purchaseId?: string | number;
}

function PaymentSuccessContent() {
  const tr = useLocaleText();
  const searchParams = useSearchParams();
  const { refreshSubscription, refreshUser } = useAuth();
  const trackedSubscriptionRef = useRef(false);

  const gateway = (searchParams?.get('gateway') || 'sslcommerz').toLowerCase();
  const tranId = searchParams?.get('tran_id') || '';
  const callbackStatus = (searchParams?.get('status') || '').toLowerCase();
  const callbackMessage = searchParams?.get('message') || '';
  const isFreeParam = searchParams?.get('free') === '1';
  const isTrialParam = searchParams?.get('trial') === '1';
  const trialDaysParam = searchParams?.get('days') || '';

  const [isVerifying, setIsVerifying] = useState(true);
  const [confirmed, setConfirmed] = useState<ConfirmedOrder | null>(null);
  const [pendingMessage, setPendingMessage] = useState<string | null>(null);
  const [errorMessage, setErrorMessage] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;

    async function verify() {
      setIsVerifying(true);
      setConfirmed(null);
      setPendingMessage(null);
      setErrorMessage(null);

      // Verify free or trial enrollment directly against the backend entitlement API — never trust URL flags alone.
      if (isFreeParam || isTrialParam) {
        try {
          const status = await api.getUserSubscription();
          if (cancelled) return;

          if (!status?.has_active_subscription) {
            setErrorMessage(
              isTrialParam
                ? 'We could not confirm an active free trial on your account. Please check your billing page or try again.'
                : 'We could not confirm an active free plan on your account. Please check your billing page or try again.'
            );
            return;
          }

          await Promise.all([refreshSubscription(), refreshUser()]);
          if (cancelled) return;

          const confirmedKind: ConfirmationKind = isTrialParam ? 'trial' : 'free';
          setConfirmed({
            kind: confirmedKind,
            planName: status.subscription?.name || status.plan?.name,
            trialDays: trialDaysParam || (status.days_left ? String(status.days_left) : undefined),
          });

          if (!trackedSubscriptionRef.current) {
            trackedSubscriptionRef.current = true;
            trackVisitorEvent('subscription_completed', { path: '/payment-success' });
          }
        } catch (err: unknown) {
          if (!cancelled) {
            setErrorMessage(err instanceof Error ? err.message : 'Unable to verify enrollment status.');
          }
        } finally {
          if (!cancelled) setIsVerifying(false);
        }
        return;
      }

      if (gateway !== 'sslcommerz') {
        setErrorMessage('Unsupported payment gateway. Only SSLCOMMERZ payments are supported.');
        setIsVerifying(false);
        return;
      }

      if (callbackStatus === 'failed' || callbackStatus === 'cancelled') {
        setErrorMessage(
          callbackMessage ||
            (callbackStatus === 'cancelled'
              ? 'Payment was cancelled. No charge was confirmed.'
              : 'Payment failed at SSLCOMMERZ. No entitlement was activated.')
        );
        setIsVerifying(false);
        return;
      }

      if (!tranId) {
        setErrorMessage('Transaction reference is missing. No purchase or subscription changes were confirmed.');
        setIsVerifying(false);
        return;
      }

      try {
        let statusRes = await api.getSslcommerzStatus(tranId);
        for (
          let attempt = 1;
          attempt < 4 && !cancelled && !statusRes.fulfilled && statusRes.status === 'pending';
          attempt += 1
        ) {
          await new Promise((resolve) => setTimeout(resolve, 2500));
          if (cancelled) return;
          statusRes = await api.getSslcommerzStatus(tranId);
        }

        if (cancelled) return;

        if (statusRes.fulfilled) {
          await Promise.all([refreshSubscription(), refreshUser()]);
          if (cancelled) return;

          const isPpv =
            statusRes.purchase_type === 'ppv' ||
            statusRes.purchase_type === 'rental' ||
            statusRes.purchase_type === 'pay_per_view';
          setConfirmed({
            kind: isPpv ? 'ppv' : 'subscription',
            tranId: statusRes.tran_id,
            amountMinor: statusRes.amount_minor,
            currency: statusRes.currency,
            purchaseId: statusRes.purchase_id,
          });

          if (!isPpv && !trackedSubscriptionRef.current) {
            trackedSubscriptionRef.current = true;
            trackVisitorEvent('subscription_completed', { path: '/payment-success' });
          }
        } else if (statusRes.status === 'risk_held') {
          setPendingMessage(
            callbackMessage ||
              'Your payment is currently under security review and will activate automatically once cleared.'
          );
        } else if (statusRes.status === 'failed' || statusRes.status === 'cancelled') {
          setErrorMessage(
            callbackMessage ||
              (statusRes.status === 'cancelled'
                ? 'Your SSLCOMMERZ payment was cancelled.'
                : 'Your SSLCOMMERZ payment was not completed.')
          );
        } else {
          setPendingMessage(
            callbackMessage ||
              'Your SSLCOMMERZ payment is still pending confirmation. Check your billing history shortly.'
          );
        }
      } catch (err: unknown) {
        if (!cancelled) {
          setErrorMessage(
            err instanceof Error
              ? err.message
              : 'Unable to verify transaction reference. It may be invalid or belong to another account.'
          );
        }
      } finally {
        if (!cancelled) setIsVerifying(false);
      }
    }

    void verify();
    return () => {
      cancelled = true;
    };
  }, [tranId, callbackStatus, callbackMessage, gateway, isFreeParam, isTrialParam, trialDaysParam, refreshSubscription, refreshUser]);

  if (isVerifying) {
    return (
      <div data-testid="payment-verifying" className="min-h-screen pt-32 text-center text-white space-y-4">
        <Spinner size="lg" className="mx-auto" />
        <h2 className="text-xl font-bold">{tr('Verifying your payment...')}</h2>
        <p className="text-sm text-gray-400">{tr('Please do not close or refresh this window.')}</p>
      </div>
    );
  }

  if (pendingMessage) {
    return (
      <div data-testid="payment-pending" className="min-h-screen pt-32 text-center text-white max-w-md mx-auto px-4 space-y-4">
        <div className="w-16 h-16 rounded-full bg-amber-500/20 text-amber-400 border border-amber-500/30 flex items-center justify-center mx-auto">
          <Clock className="w-8 h-8" />
        </div>
        <h2 className="text-2xl font-bold">{tr('Payment Verification Pending')}</h2>
        <p className="text-sm text-gray-300">{pendingMessage}</p>
        <div className="flex flex-wrap justify-center gap-3 pt-2">
          <Link
            href="/account/billing"
            className="inline-block bg-[#E5B869] text-black font-bold py-2.5 px-5 rounded-xl text-sm"
          >
            {tr('View Billing History')}
          </Link>
          <Link
            href="/"
            className="inline-block bg-white/10 text-white font-semibold py-2.5 px-5 rounded-xl text-sm border border-white/10"
          >
            {tr('Back to Home')}
          </Link>
        </div>
      </div>
    );
  }

  if (errorMessage || !confirmed) {
    return (
      <div data-testid="payment-error" className="min-h-screen pt-32 text-center text-white max-w-md mx-auto px-4 space-y-4">
        <div className="w-16 h-16 rounded-full bg-red-600/20 text-red-500 border border-red-500/30 flex items-center justify-center mx-auto">
          <AlertTriangle className="w-8 h-8" />
        </div>
        <h2 className="text-2xl font-bold">{tr('Payment Issue')}</h2>
        <p className="text-sm text-gray-400">{errorMessage || 'Payment could not be verified.'}</p>
        <div className="flex flex-wrap justify-center gap-3 pt-2">
          <Link
            href="/pricing"
            className="inline-block bg-red-600 text-white font-bold py-3 px-6 rounded-xl"
          >
            {tr('Return to Pricing')}
          </Link>
          <Link
            href="/account/billing"
            className="inline-block bg-white/10 text-white font-semibold py-3 px-5 rounded-xl border border-white/10"
          >
            {tr('Billing History')}
          </Link>
        </div>
      </div>
    );
  }

  const isPpv = confirmed.kind === 'ppv';
  const isTrial = confirmed.kind === 'trial';
  const isFree = confirmed.kind === 'free';

  return (
    <div data-testid="payment-confirmed" data-confirmation-kind={confirmed.kind} className="min-h-screen pt-28 px-4 max-w-xl mx-auto text-center space-y-6 pb-20">
      <div className="w-20 h-20 rounded-full bg-green-500/20 text-green-400 border border-green-500/30 flex items-center justify-center mx-auto shadow-2xl">
        <CheckCircle2 className="w-10 h-10" />
      </div>

      <div className="space-y-2">
        <div className="inline-flex items-center space-x-1.5 bg-amber-500/20 text-amber-300 border border-amber-500/30 px-3 py-1 rounded-full text-xs font-bold uppercase tracking-wider">
          {isPpv ? <Film className="w-3.5 h-3.5" /> : <Crown className="w-3.5 h-3.5" />}
          <span>
            {isPpv
              ? tr('Rental Unlocked')
              : isTrial
                ? tr('Free Trial Activated')
                : isFree
                  ? tr('Free Plan Activated')
                  : tr('VIP Member Activated')}
          </span>
        </div>
        <h1 className="text-3xl font-black text-white">
          {isPpv
            ? tr('Rental Purchase Confirmed!')
            : isTrial
              ? tr('Your Free Trial Has Started!')
              : isFree
                ? tr('Your Plan Is Active!')
                : tr('Payment Successful!')}
        </h1>
        <p className="text-sm text-gray-300">
          {isPpv
            ? tr('Your pay-per-view rental has been verified and unlocked for your account.')
            : isTrial
              ? confirmed.trialDays
                ? `Enjoy ${confirmed.trialDays} days of unlimited access to movies, series, and live television.`
                : tr('Your free trial is now active. You have unlimited access to movies, series, and live television.')
              : tr('Your subscription is now active. You have unlimited access to movies, series, and live television.')}
        </p>
      </div>

      <div className="glass-card p-6 rounded-2xl text-left space-y-3 text-xs text-gray-300">
        <div className="flex justify-between pb-2 border-b border-white/10">
          <span className="text-gray-400">{tr('Status')}</span>
          <span className="text-green-400 font-bold">
            {isPpv
              ? tr('Unlocked')
              : isTrial
                ? confirmed.trialDays
                  ? `${confirmed.trialDays}-Day Trial Active`
                  : tr('Trial Active')
                : tr('Active')}
          </span>
        </div>
        {confirmed.planName && (
          <div className="flex justify-between">
            <span className="text-gray-400">{tr('Plan')}</span>
            <span className="text-white font-semibold">{confirmed.planName}</span>
          </div>
        )}
        {confirmed.tranId && (
          <div className="flex justify-between">
            <span className="text-gray-400">{tr('Transaction Reference')}</span>
            <span className="text-white font-mono">{confirmed.tranId}</span>
          </div>
        )}
        {confirmed.amountMinor !== undefined && (
          <div className="flex justify-between">
            <span className="text-gray-400">{tr('Amount Paid')}</span>
            <span className="text-white font-semibold">
              {formatBdt(confirmed.amountMinor / 100, confirmed.currency || 'BDT')}
            </span>
          </div>
        )}
      </div>

      <div className="flex flex-col sm:flex-row gap-3">
        <Link
          href={isPpv ? '/account/billing' : '/'}
          className="flex-1 bg-red-600 hover:bg-red-700 text-white font-bold py-3.5 px-6 rounded-xl shadow-lg shadow-red-600/40 flex items-center justify-center space-x-2 transition-transform active:scale-95"
        >
          <Sparkles className="w-4 h-4" />
          <span>{isPpv ? tr('View My Rentals & Billing') : tr('Start Streaming Now')}</span>
          <ArrowRight className="w-4 h-4" />
        </Link>
        <Link
          href="/account/billing"
          className="sm:w-auto bg-white/10 hover:bg-white/15 text-white font-semibold py-3.5 px-5 rounded-xl border border-white/10 flex items-center justify-center"
        >
          {tr('Billing')}
        </Link>
      </div>
    </div>
  );
}

export default function PaymentSuccessPage() {
  const tr = useLocaleText();
  return (
    <Suspense fallback={<div className="min-h-screen pt-32 text-center text-white">{tr('Loading...')}</div>}>
      <PaymentSuccessContent />
    </Suspense>
  );
}
