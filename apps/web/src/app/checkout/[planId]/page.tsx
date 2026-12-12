'use client';

import React, { useCallback, useEffect, useState, useMemo } from 'react';
import { useParams, useRouter } from 'next/navigation';
import { api } from '@/lib/api';
import { PriceCalculation, PaymentMethodsData, AppConfiguration, TrialEligibility } from '@/types';
import { useAuth, useLanguage } from '@/providers';
import { Spinner } from '@/components/ui';
import { Crown, Tag, Shield, CreditCard, Lock, ArrowRight, CheckCircle2, Sparkles, AlertCircle } from 'lucide-react';

interface GatewayOption {
  id: string;
  name: string;
  description: string;
  icon: typeof CreditCard;
}

export default function CheckoutPage() {
  const params = useParams();
  const router = useRouter();
  const { user } = useAuth();
  const { t } = useLanguage();
  const planId = typeof params?.planId === 'string' ? params.planId : '';
  const isLegacyNumericPlanId = /^\d+$/.test(planId);
  const isUuidPlanId = /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(planId);
  const isValidPlanId = isUuidPlanId || isLegacyNumericPlanId;

  const [calculation, setCalculation] = useState<PriceCalculation | null>(null);
  const [appConfig, setAppConfig] = useState<AppConfiguration | null>(null);
  const [activeGateways, setActiveGateways] = useState<GatewayOption[]>([]);
  const [selectedGateway, setSelectedGateway] = useState<string>('sslcommerz');
  const [couponCode, setCouponCode] = useState('');
  const [appliedCoupon, setAppliedCoupon] = useState<string | null>(null);
  const [couponError, setCouponError] = useState<string | null>(null);
  const [pricingPlanId, setPricingPlanId] = useState<string | null>(null);
  const [isPricingLoading, setIsPricingLoading] = useState(true);
  const [isGatewaysLoading, setIsGatewaysLoading] = useState(true);
  const [isProcessing, setIsProcessing] = useState(false);
  const [checkoutError, setCheckoutError] = useState<string | null>(null);
  const [trialEligibility, setTrialEligibility] = useState<TrialEligibility | null>(null);
  const [useTrial, setUseTrial] = useState(true);
  const isLoading = isValidPlanId && (isPricingLoading || pricingPlanId !== planId);

  // Currency resolver (BDT / ৳ default for Bangladesh)
  const currencySymbol = useMemo(() => {
    const code = (calculation?.currency || appConfig?.currency?.currency_code || 'BDT').toUpperCase();
    if (code === 'BDT') return '৳';
    return appConfig?.currency?.currency_symbol || code;
  }, [calculation, appConfig]);

  // Load SSLCOMMERZ gateway availability and app configuration
  useEffect(() => {
    let active = true;
    async function loadConfigAndGateways() {
      setIsGatewaysLoading(true);
      try {
        const [methods, config] = await Promise.all([
          api.getPaymentMethods().catch(() => ({} as PaymentMethodsData)),
          api.getAppConfiguration().catch(() => ({} as AppConfiguration)),
        ]);

        if (!active) return;
        if (config) setAppConfig(config);

        const sslEnabled = methods?.sslcommerz?.enabled === true;
        const available: GatewayOption[] = sslEnabled
          ? [
              {
                id: 'sslcommerz',
                name: 'SSLCOMMERZ',
                description: 'bKash, Nagad, Rocket, Visa, Mastercard & NetBanking (BDT)',
                icon: Shield,
              },
            ]
          : [];

        setActiveGateways(available);
        setSelectedGateway(sslEnabled ? 'sslcommerz' : '');
      } catch {
        if (!active) return;
        setActiveGateways([]);
        setSelectedGateway('');
      } finally {
        if (active) setIsGatewaysLoading(false);
      }
    }

    void loadConfigAndGateways();
    return () => {
      active = false;
    };
  }, []);

  const acceptPriceCalculation = useCallback((calc: PriceCalculation) => {
    setCalculation(calc);
    setPricingPlanId(planId);
    if (calc.trial_eligibility) {
      setTrialEligibility(calc.trial_eligibility);
    }
    if (isLegacyNumericPlanId && calc.public_id && calc.public_id !== planId) {
      router.replace(`/checkout/${calc.public_id}`);
    }
  }, [isLegacyNumericPlanId, planId, router]);

  // Load live pricing breakdown
  const loadPricing = async (code?: string) => {
    setIsPricingLoading(true);
    setCouponError(null);
    try {
      const calc = await api.calculatePrice(planId, code);
      acceptPriceCalculation(calc);
      if (code) {
        setAppliedCoupon(code);
      }
    } catch (err: unknown) {
      if (code) {
        setCouponError(err instanceof Error ? err.message : t('invalid_coupon', 'Invalid promo code'));
      } else {
        setCalculation(null);
        setPricingPlanId(planId);
      }
    } finally {
      setIsPricingLoading(false);
    }
  };

  useEffect(() => {
    if (!isValidPlanId) return;

    let active = true;
    void api.calculatePrice(planId)
      .then((calc) => {
        if (!active) return;
        acceptPriceCalculation(calc);
      })
      .catch(() => {
        if (active) {
          setCalculation(null);
          setPricingPlanId(planId);
        }
      })
      .finally(() => {
        if (active) setIsPricingLoading(false);
      });

    return () => {
      active = false;
    };
  }, [acceptPriceCalculation, planId, isValidPlanId]);

  useEffect(() => {
    if (!isValidPlanId || !user) return;
    let active = true;
    void api.getTrialEligibility(planId)
      .then((eligibility) => {
        if (active) setTrialEligibility(eligibility);
      })
      .catch(() => {
        // Non-blocking: checkout still works without trial banner
      });
    return () => {
      active = false;
    };
  }, [planId, isValidPlanId, user]);

  const isTrialActive = Boolean(trialEligibility?.eligible && useTrial);
  const isFreePlan = Number(calculation?.total_amount ?? 0) <= 0;
  const isGatewayAvailable = activeGateways.some((gw) => gw.id === 'sslcommerz');
  const requiresPaidGateway = !isTrialActive && !isFreePlan;
  const isCheckoutBlocked = requiresPaidGateway && (!isGatewayAvailable || !selectedGateway);

  const handleApplyCoupon = (e: React.FormEvent) => {
    e.preventDefault();
    if (couponCode.trim()) {
      loadPricing(couponCode.trim());
    }
  };

  const handleRemoveCoupon = () => {
    setCouponCode('');
    setAppliedCoupon(null);
    loadPricing();
  };

  const handleCheckout = async () => {
    if (!user) {
      router.push(`/login?redirect=/checkout/${planId}`);
      return;
    }

    if (isCheckoutBlocked) {
      setCheckoutError('SSLCOMMERZ payment gateway is currently unavailable. Please try again later.');
      return;
    }

    setCheckoutError(null);
    setIsProcessing(true);
    try {
      const res = await api.processSubscriptionPayment({
        plan_id: planId,
        payment_method: isTrialActive ? 'trial' : isFreePlan ? 'free' : 'sslcommerz',
        coupon_code: appliedCoupon || undefined,
        redirect_url: `${window.location.origin}/payment-success`,
        use_trial: isTrialActive,
        ...(isTrialActive ? { enroll_trial_only: true } : {}),
      });

      if (res.is_trial) {
        const days = res.trial_days ?? trialEligibility?.trial_days ?? 0;
        router.push(`/payment-success?trial=1&days=${encodeURIComponent(String(days))}`);
      } else if (res.is_free) {
        router.push('/payment-success?free=1');
      } else if (res.redirect_url) {
        window.location.href = res.redirect_url;
      } else {
        setCheckoutError('Payment initiation did not return a checkout redirect URL.');
      }
    } catch (err: unknown) {
      setCheckoutError(err instanceof Error ? err.message : t('payment_failed', 'Payment initiation failed. Please try again.'));
    } finally {
      setIsProcessing(false);
    }
  };

  if (isLoading) {
    return (
      <div className="min-h-screen pt-36 text-center text-white space-y-4">
        <Spinner size="lg" label={t('loading_checkout', 'Calculating secure checkout pricing...')} />
      </div>
    );
  }

  if (!isValidPlanId || !calculation) {
    return (
      <div className="min-h-screen pt-36 text-center text-white px-4 space-y-4">
        <h2 className="text-xl font-bold">{isValidPlanId ? t('unable_load_pricing', 'Unable to load plan pricing') : 'This plan link is invalid'}</h2>
        <p className="text-sm text-gray-400">
          {isValidPlanId ? t('could_not_retrieve_pricing', 'Could not retrieve pricing details for the requested plan.') : 'Please choose a plan from the pricing page and try again.'}
        </p>
        {isValidPlanId ? (
          <button
            type="button"
            onClick={() => loadPricing()}
            className="px-6 py-2.5 rounded-full bg-[#E5B869] text-black font-bold text-xs hover:bg-[#f3cf8a] transition-all cursor-pointer"
          >
            {t('try_again', 'Try Again')}
          </button>
        ) : (
          <button type="button" onClick={() => router.push('/pricing')} className="px-6 py-2.5 rounded-full bg-[#E5B869] text-black font-bold text-xs hover:bg-[#f3cf8a] transition-all cursor-pointer">
          {t('nav_pricing')}
          </button>
        )}
      </div>
    );
  }

  return (
    <div className="min-h-screen pt-24 px-4 sm:px-6 lg:px-8 max-w-5xl mx-auto pb-24">
      <div className="mb-8">
        <h1 className="text-2xl sm:text-3xl font-extrabold text-white">
          {t('complete_order', 'Complete Your Order')}
        </h1>
        <p className="text-xs sm:text-sm text-gray-400 mt-1">
          {t('checkout_subtitle', 'Review your VIP subscription plan and proceed to secure checkout.')}
        </p>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-3 gap-8 items-start">
        {/* Left 2 Cols: Order Summary & Dynamic Payment Gateway Selection */}
        <div className="md:col-span-2 space-y-6">
          {/* Trial Eligibility Banner */}
          {trialEligibility && (
            <div
              className={`glass-card p-5 rounded-2xl border backdrop-blur-xl space-y-2.5 ${
                trialEligibility.eligible
                  ? 'border-emerald-500/40 bg-emerald-500/10'
                  : 'border-amber-500/30 bg-amber-500/10'
              }`}
            >
              {trialEligibility.eligible ? (
                <>
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center space-x-2 text-emerald-300 font-bold text-sm">
                      <Sparkles className="w-4 h-4" />
                      <span>{trialEligibility.trial_days}-day free trial available</span>
                    </div>
                    <span className="text-xs font-extrabold px-2.5 py-1 rounded-full bg-emerald-500/20 text-emerald-300 border border-emerald-500/30">
                      {currencySymbol}0.00 due today
                    </span>
                  </div>
                  <p className="text-xs text-gray-300">
                    {trialEligibility.requires_payment_method
                      ? 'A valid payment card is required to verify your account for the trial. You will not be charged today.'
                      : 'Start watching immediately with no upfront charge.'}
                  </p>
                  {trialEligibility.can_purchase_paid && (
                    <div className="pt-1">
                      <button
                        type="button"
                        onClick={() => {
                          setUseTrial((prev) => !prev);
                          setCheckoutError(null);
                        }}
                        className="text-xs font-semibold text-[#E5B869] hover:underline cursor-pointer"
                      >
                        {useTrial ? 'Opt out of trial and pay normally today' : 'Use free trial instead'}
                      </button>
                    </div>
                  )}
                </>
              ) : (
                <div className="flex items-start space-x-2.5 text-amber-200 text-xs">
                  <AlertCircle className="w-4 h-4 text-amber-400 flex-shrink-0 mt-0.5" />
                  <div>
                    <p className="font-semibold">Free trial unavailable</p>
                    <p className="text-gray-300 mt-0.5">
                      {trialEligibility.reason || 'This account is not eligible for a free trial on this plan.'}
                    </p>
                  </div>
                </div>
              )}
            </div>
          )}

          {/* Plan Details Card */}
          <div className="glass-card p-6 rounded-2xl space-y-4 border border-white/10 bg-[#090e15]/90 backdrop-blur-xl">
            <div className="flex items-center justify-between pb-4 border-b border-white/10">
              <div className="flex items-center space-x-3">
                <div className="w-11 h-11 rounded-2xl bg-[#E5B869]/20 border border-[#E5B869]/40 text-[#E5B869] flex items-center justify-center font-bold shadow-lg">
                  <Crown className="w-6 h-6" />
                </div>
                <div>
                  <h3 className="font-bold text-white text-base">
                    {calculation.plan_name || 'VIP Membership Plan'}
                  </h3>
                  <span className="text-xs text-gray-400">
                    {t('unlimited_streaming', 'Unlimited 4K Ultra HD Streaming across all devices')}
                  </span>
                </div>
              </div>
              <span className="text-xl font-black text-white">
                {currencySymbol}
                {calculation.original_price}
              </span>
            </div>

            {/* Dynamic Payment Gateways */}
            <div className="space-y-3 pt-2">
              <h4 className="text-xs font-bold text-gray-300 uppercase tracking-wider">
                {t('select_payment_method', 'Select Payment Method')}
              </h4>

              {isGatewaysLoading ? (
                <p className="text-xs text-gray-400">Checking payment gateway availability...</p>
              ) : activeGateways.length > 0 ? (
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  {activeGateways.map((gw) => {
                    const Icon = gw.icon;
                    const isSelected = selectedGateway === gw.id;
                    return (
                      <button
                        key={gw.id}
                        type="button"
                        data-testid={`gateway-${gw.id}`}
                        onClick={() => setSelectedGateway(gw.id)}
                        className={`p-4 rounded-xl border flex items-start space-x-3 text-left transition-all cursor-pointer relative ${
                          isSelected
                            ? 'border-[#E5B869] bg-[#E5B869]/15 shadow-md shadow-[#E5B869]/10'
                            : 'border-white/10 bg-white/[0.03] hover:bg-white/[0.07] hover:border-white/20'
                        }`}
                      >
                        <div
                          className={`w-9 h-9 rounded-xl flex items-center justify-center flex-shrink-0 ${
                            isSelected
                              ? 'bg-[#E5B869] text-black'
                              : 'bg-white/5 text-gray-300'
                          }`}
                        >
                          <Icon className="w-5 h-5" />
                        </div>
                        <div className="min-w-0 flex-1">
                          <div className="flex items-center justify-between">
                            <p className="font-semibold text-xs text-white truncate">{gw.name}</p>
                            {isSelected && <CheckCircle2 className="w-4 h-4 text-[#E5B869]" />}
                          </div>
                          <p className="text-[11px] text-gray-400 mt-0.5 line-clamp-1">{gw.description}</p>
                        </div>
                      </button>
                    );
                  })}
                </div>
              ) : (
                <div
                  data-testid="payment-gateway-unavailable"
                  className="p-4 rounded-xl border border-amber-500/30 bg-amber-500/10 flex items-start space-x-2.5 text-xs text-amber-200"
                >
                  <AlertCircle className="w-4 h-4 text-amber-400 flex-shrink-0 mt-0.5" />
                  <div>
                    <p className="font-semibold">Payment gateway currently unavailable</p>
                    <p className="text-gray-300 mt-0.5">
                      SSLCOMMERZ checkout is not enabled right now.{' '}
                      {isTrialActive || isFreePlan
                        ? 'You can still complete your eligible free or trial enrollment.'
                        : 'Paid checkout cannot be submitted until the gateway is configured.'}
                    </p>
                  </div>
                </div>
              )}
            </div>
          </div>

          {/* Promo Code Section */}
          <div className="glass-card p-6 rounded-2xl space-y-3 border border-white/10 bg-[#090e15]/90 backdrop-blur-xl">
            <h4 className="text-xs font-bold text-gray-300 uppercase tracking-wider flex items-center space-x-1.5">
              <Tag className="w-3.5 h-3.5 text-[#E5B869]" />
              <span>{t('promo_code', 'Promo Code / Discount Coupon')}</span>
            </h4>

            {appliedCoupon ? (
              <div className="flex items-center justify-between bg-emerald-500/10 border border-emerald-500/30 text-emerald-400 px-4 py-2.5 rounded-xl text-xs">
                <span>
                  {t('coupon_applied', 'Coupon')} &ldquo;{appliedCoupon}&rdquo; {t('applied_successfully', 'applied successfully!')}
                </span>
                <button
                  type="button"
                  onClick={handleRemoveCoupon}
                  className="text-red-400 hover:text-red-300 hover:underline font-bold cursor-pointer"
                >
                  {t('remove', 'Remove')}
                </button>
              </div>
            ) : (
              <form onSubmit={handleApplyCoupon} className="flex gap-2">
                <input
                  type="text"
                  value={couponCode}
                  onChange={(e) => setCouponCode(e.target.value.toUpperCase())}
                  placeholder={t('enter_coupon', 'Enter code (e.g. NOOR20)')}
                  className="flex-1 bg-white/5 border border-white/10 text-white text-xs px-4 py-2.5 rounded-xl focus:outline-none focus:border-[#E5B869] uppercase font-mono"
                />
                <button
                  type="submit"
                  className="bg-white/10 hover:bg-white/20 text-white text-xs font-bold px-5 py-2.5 rounded-xl transition-colors border border-white/10 cursor-pointer"
                >
                  {t('apply', 'Apply')}
                </button>
              </form>
            )}

            {couponError && (
              <p className="text-xs text-red-400 font-medium">{couponError}</p>
            )}
          </div>
        </div>

        {/* Right Col: Price Breakdown & Checkout Action */}
        <div className="glass-card p-6 rounded-2xl space-y-4 border border-white/10 bg-[#090e15]/90 backdrop-blur-xl">
          <h3 className="font-bold text-white text-base pb-3 border-b border-white/10">
            {t('order_summary', 'Order Summary')}
          </h3>

          <div className="space-y-2.5 text-xs text-gray-300">
            <div className="flex justify-between">
              <span>{t('original_price', 'Original Price')}</span>
              <span>
                {currencySymbol}
                {calculation.original_price}
              </span>
            </div>

            {calculation.plan_discount_amount ? (
              <div className="flex justify-between text-emerald-400 font-medium">
                <span>{t('plan_discount', 'Plan Discount')}</span>
                <span>
                  -{currencySymbol}
                  {calculation.plan_discount_amount}
                </span>
              </div>
            ) : null}

            {calculation.coupon_discount_amount ? (
              <div className="flex justify-between text-emerald-400 font-medium">
                <span>{t('coupon_discount', 'Coupon Discount')}</span>
                <span>
                  -{currencySymbol}
                  {calculation.coupon_discount_amount}
                </span>
              </div>
            ) : null}

            {calculation.taxes?.map((tItem, idx) => (
              <div key={idx} className="flex justify-between text-gray-400">
                <span>{tItem.title}</span>
                <span>
                  {currencySymbol}
                  {tItem.tax_amount}
                </span>
              </div>
            ))}

            <div className="pt-3 border-t border-white/10 flex justify-between items-baseline text-white">
              <span className="font-bold text-sm">{t('total_due', 'Total Due Today')}</span>
              <span className="font-black text-2xl text-[#E5B869]">
                {currencySymbol}
                {isTrialActive ? '0.00' : calculation.total_amount}
              </span>
            </div>
            {isTrialActive && (
              <p className="text-[11px] text-emerald-400">
                Includes {trialEligibility?.trial_days}-day free trial ({currencySymbol}{calculation.total_amount} after trial).
              </p>
            )}
          </div>

          {checkoutError && (
            <div
              data-testid="checkout-error"
              className="p-3 rounded-xl border border-red-500/30 bg-red-500/10 text-xs text-red-300 font-medium"
            >
              {checkoutError}
            </div>
          )}

          <button
            type="button"
            data-testid="checkout-submit-btn"
            onClick={handleCheckout}
            disabled={isProcessing || isLoading || isGatewaysLoading || isCheckoutBlocked}
            className="w-full bg-[#E5B869] hover:bg-[#f3cf8a] disabled:opacity-50 disabled:cursor-not-allowed text-black font-extrabold py-3.5 rounded-xl shadow-lg shadow-[#E5B869]/25 flex items-center justify-center space-x-2 text-sm transition-all cursor-pointer hover:scale-[1.01] active:scale-95 mt-4"
          >
            {isProcessing ? (
              <span>{t('connecting_gateway', 'Connecting to SSLCOMMERZ...')}</span>
            ) : isTrialActive ? (
              <>
                <Sparkles className="w-4 h-4" />
                <span>{`Start ${trialEligibility?.trial_days}-Day Free Trial`}</span>
                <ArrowRight className="w-4 h-4" />
              </>
            ) : isFreePlan ? (
              <>
                <CheckCircle2 className="w-4 h-4" />
                <span>Activate Free Plan</span>
                <ArrowRight className="w-4 h-4" />
              </>
            ) : !isGatewayAvailable ? (
              <span>Payment Gateway Unavailable</span>
            ) : (
              <>
                <Lock className="w-4 h-4" />
                <span>{t('pay_securely', 'Pay with SSLCOMMERZ')}</span>
                <ArrowRight className="w-4 h-4" />
              </>
            )}
          </button>

          <p className="text-[11px] text-gray-400 text-center flex items-center justify-center space-x-1 pt-2">
            <Shield className="w-3.5 h-3.5 text-[#E5B869]" />
            <span>{t('encrypted_checkout', '256-bit SSL encrypted & authentic checkout')}</span>
          </p>
        </div>
      </div>
    </div>
  );
}
