import type { SubscriptionStatus, User } from '@/types';

export interface PremiumSummary {
  isPremium: boolean;
  planName: string;
  daysRemaining: number | null;
}

/**
 * Derive authoritative client-side UI presentation state for subscribed members
 * without overriding backend playback or billing authorization.
 */
export function getPremiumSummary(
  user: User | null | undefined,
  subscription: SubscriptionStatus | null | undefined
): PremiumSummary {
  const isPremium = Boolean(subscription?.has_active_subscription || user?.is_subscribe === 1);
  const planName =
    subscription?.plan?.name ||
    subscription?.subscription?.name ||
    'VIP';
  const daysRemaining =
    typeof subscription?.days_left === 'number' && subscription.days_left >= 0
      ? subscription.days_left
      : null;

  return { isPremium, planName, daysRemaining };
}
