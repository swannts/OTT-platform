'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useFieldArray, useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Divider from '@mui/material/Divider';
import Drawer from '@mui/material/Drawer';
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { TableSkeletonRows } from 'src/components/skeletons';
import { StatusChip, ActionButton } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { Iconify } from 'src/components/iconify';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  archiveCoupon as archiveCouponThunk,
  archiveSubscriptionPlan,
  cancelSubscriptionAtPeriodEnd,
  createCoupon,
  createSubscriptionPlan,
  createTrialPolicy,
  fetchCoupons,
  fetchSubscriberDetail,
  fetchSubscribers,
  fetchSubscriptionPerformance,
  fetchSubscriptionPlans,
  fetchSubscriptionPricingOptions,
  fetchTrialPolicies,
  selectSubscriptions,
  simulateSubscriptionEntitlements,
  updateCoupon,
  updateSubscriptionPlan,
  updateTrialPolicy,
} from 'src/store/slices/subscriptionsSlice';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { EntityAnalyticsDrawer } from 'src/features/analytics/components/EntityAnalyticsDrawer';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const emptyPlan = {
  name: '',
  name_translations: { bn: '' },
  price: '',
  level: 1,
  duration: 'month',
  duration_value: 1,
  trial_days: 0,
  device_limit: 1,
  profile_limit: 1,
  simultaneous_streams: 1,
  max_video_quality: '',
  description: '',
  status: 'true',
  regional_prices: [],
};
const emptyCoupon = {
  code: '',
  discount: '',
  discount_type: 'percentage',
  max_redemptions: '',
  per_user_limit: '',
  subscription_plan_ids: [],
  start_date: '',
  expire_date: '',
  description: '',
  status: 'true',
};
const emptyTrialPolicy = {
  name: '',
  trial_days: 7,
  subscription_plan_id: '',
  first_subscription_only: true,
  status: true,
  description: '',
};
const defaultSubscriberFilters = { search: '', status: '', lifecycle: '', plan_id: '', from: '', to: '' };
const defaultSimulation = { plan_id: '', required_plan_level: 1, profile_count: 1, device_count: 1, stream_count: 1, requested_video_quality: '720' };

const errorMessage = (error) => (typeof error === 'string' ? error : error?.response?.data?.message || error?.message || 'The subscription request could not be completed.');
const numberOrNull = (value) => (value === '' || value === null || value === undefined || Number(value) === 0 ? null : Number(value));

const PlanSchema = zod.object({
  name: zod.string().trim().min(1, 'Plan name (English) is required.').max(120),
  name_translations: zod.object({ bn: zod.string().max(120).optional().default('') }).optional().default({ bn: '' }),
  price: zod.coerce.number().min(0, 'Base price must be 0 or greater.'),
  level: zod.coerce.number().min(0, 'Entitlement level must be 0 or greater.'),
  duration: zod.string().min(1),
  duration_value: zod.coerce.number().min(1).max(120),
  trial_days: zod.coerce.number().min(0).max(90).optional().default(0),
  device_limit: zod.union([zod.coerce.number().min(1).max(100), zod.literal('')]).optional().default(''),
  profile_limit: zod.union([zod.coerce.number().min(1).max(50), zod.literal('')]).optional().default(''),
  simultaneous_streams: zod.union([zod.coerce.number().min(1).max(10), zod.literal('')]).optional().default(''),
  max_video_quality: zod.string().optional().default(''),
  description: zod.string().optional().default(''),
  status: zod.string().optional().default('true'),
  regional_prices: zod.array(zod.object({
    country_code: zod.string().optional().default(''),
    currency_code: zod.string().optional().default(''),
    amount: zod.union([zod.coerce.number().min(0), zod.literal('')]).optional().default(''),
  })).optional().default([]),
});

const CouponSchema = zod.object({
  code: zod.string().trim().min(1, 'Coupon code is required.').max(64),
  discount_type: zod.string().min(1),
  discount: zod.coerce.number().min(0),
  max_redemptions: zod.union([zod.coerce.number(), zod.literal('')]).optional().default(''),
  per_user_limit: zod.union([zod.coerce.number(), zod.literal('')]).optional().default(''),
  subscription_plan_ids: zod.array(zod.string()).min(1, 'Select at least one eligible plan.'),
  start_date: zod.string().optional().default(''),
  expire_date: zod.string().optional().default(''),
  description: zod.string().optional().default(''),
  status: zod.string().default('true'),
});

const TrialPolicySchema = zod.object({
  name: zod.string().trim().min(1, 'Policy name is required.'),
  trial_days: zod.coerce.number().min(1).max(90),
  subscription_plan_id: zod.string().optional().default(''),
  description: zod.string().optional().default(''),
  first_subscription_only: zod.boolean().default(true),
  status: zod.boolean().default(true),
});

const SimulationSchema = zod.object({
  plan_id: zod.union([zod.string().min(1, 'Select a plan to test.'), zod.number()]),
  required_plan_level: zod.coerce.number().min(0),
  profile_count: zod.coerce.number().min(1),
  device_count: zod.coerce.number().min(1),
  stream_count: zod.coerce.number().min(1),
  requested_video_quality: zod.string().min(1),
});

export function SubscriptionManagementPage() {
  const dispatch = useAppDispatch();
  const { user } = useAuthContext();
  const {
    plans: plansState,
    subscribers: subscribersState,
    performance: performanceState,
    coupons: couponsState,
    trialPolicies: trialPoliciesState,
  } = useAppSelector(selectSubscriptions);
  const [pricingOptions, setPricingOptions] = useState({ countries: [], currencies: [] });
  const [subscriberPage, setSubscriberPage] = useState(0);
  const [appliedSubscriberFilters, setAppliedSubscriberFilters] = useState(defaultSubscriberFilters);
  const [selectedSubscriber, setSelectedSubscriber] = useState(null);
  const [cancelTarget, setCancelTarget] = useState(null);
  const [editingTrialPolicy, setEditingTrialPolicy] = useState(null);
  const [localLoading, setLocalLoading] = useState(true);
  const [localError, setLocalError] = useState('');
  const [notice, setNotice] = useState('');
  const [editing, setEditing] = useState(null);
  const [editingCoupon, setEditingCoupon] = useState(null);
  const [busy, setBusy] = useState(false);
  const [simulationResult, setSimulationResult] = useState(null);
  const [simulating, setSimulating] = useState(false);
  const [analyticsPlan, setAnalyticsPlan] = useState(null);

  const subscriberFilterMethods = useForm({ defaultValues: defaultSubscriberFilters });
  const simulationMethods = useForm({ resolver: zodResolver(SimulationSchema), defaultValues: defaultSimulation });
  const planMethods = useForm({ resolver: zodResolver(PlanSchema), defaultValues: emptyPlan });
  const couponMethods = useForm({ resolver: zodResolver(CouponSchema), defaultValues: emptyCoupon });
  const trialPolicyMethods = useForm({ resolver: zodResolver(TrialPolicySchema), defaultValues: emptyTrialPolicy });

  const {
    fields: regionalPriceFields,
    append: appendRegionalPrice,
    remove: removeRegionalPrice,
  } = useFieldArray({ control: planMethods.control, name: 'regional_prices' });

  const watchedRegionalPrices = useWatch({ control: planMethods.control, name: 'regional_prices' }) || [];
  const watchedSimulationPlanId = useWatch({ control: simulationMethods.control, name: 'plan_id' });
  const canView = hasPermission(user, PERMISSIONS.SUBSCRIPTIONS_VIEW);
  const canCreate = hasPermission(user, PERMISSIONS.SUBSCRIPTIONS_PLANS_CREATE);
  const canUpdate = hasPermission(user, PERMISSIONS.SUBSCRIPTIONS_PLANS_UPDATE);
  const canArchive = hasPermission(user, PERMISSIONS.SUBSCRIPTIONS_PLANS_ARCHIVE);
  const canActOnPlans = canUpdate || canArchive;
  const canManageCoupons = hasPermission(user, PERMISSIONS.SUBSCRIPTIONS_COUPONS_MANAGE);
  const canManageTrials = hasPermission(user, PERMISSIONS.SUBSCRIPTIONS_TRIALS_MANAGE);
  const canViewSubscribers = hasPermission(user, PERMISSIONS.SUBSCRIPTIONS_SUBSCRIBERS_VIEW);

  const visibleSections = useMemo(
    () => [
      'plans',
      ...(canViewSubscribers ? ['subscribers'] : []),
      'performance',
      ...(canManageCoupons ? ['coupons'] : []),
      ...(canManageTrials ? ['trials'] : []),
      'entitlements',
    ],
    [canManageCoupons, canManageTrials, canViewSubscribers],
  );
  const { value: activeSection, onChange: handleSectionChange } = useUrlTabs('/dashboard/subscriptions', visibleSections, 'plans');

  const plans = plansState.data?.data || [];
  const performance = performanceState.data?.data || [];
  const subscribers = canViewSubscribers ? (subscribersState.data?.data || []) : [];
  const subscriberMeta = subscribersState.data?.meta
    || (subscribersState.data?.total != null
      ? { total: subscribersState.data.total, per_page: subscribersState.data.per_page || 25 }
      : { total: 0, per_page: 25 });
  const coupons = canManageCoupons ? (couponsState.data?.data || []) : [];
  const trialPolicies = canManageTrials ? (trialPoliciesState.data?.data || []) : [];
  const loading = localLoading
    || plansState.loading
    || performanceState.loading
    || (canViewSubscribers && subscribersState.loading)
    || (canManageCoupons && couponsState.loading)
    || (canManageTrials && trialPoliciesState.loading);
  const error = localError
    || plansState.error
    || performanceState.error
    || (canViewSubscribers ? subscribersState.error : '')
    || (canManageCoupons ? couponsState.error : '');

  const loadSubscriptions = useCallback(async () => {
    const [, , pricingOptionsResponse] = await Promise.all([
      dispatch(fetchSubscriptionPlans({ per_page: 100 })).unwrap(),
      dispatch(fetchSubscriptionPerformance()).unwrap(),
      dispatch(fetchSubscriptionPricingOptions()).unwrap(),
    ]);
    if (canViewSubscribers) {
      await dispatch(fetchSubscribers({
        page: subscriberPage + 1,
        per_page: 25,
        ...(appliedSubscriberFilters.search ? { search: appliedSubscriberFilters.search } : {}),
        ...(appliedSubscriberFilters.status ? { status: appliedSubscriberFilters.status } : {}),
        ...(appliedSubscriberFilters.lifecycle ? { lifecycle: appliedSubscriberFilters.lifecycle } : {}),
        ...(appliedSubscriberFilters.plan_id ? { plan_id: appliedSubscriberFilters.plan_id } : {}),
        ...(appliedSubscriberFilters.from ? { from: appliedSubscriberFilters.from } : {}),
        ...(appliedSubscriberFilters.to ? { to: appliedSubscriberFilters.to } : {}),
      })).unwrap();
    }
    if (canManageCoupons) {
      await dispatch(fetchCoupons({ per_page: 100 })).unwrap();
    }
    if (canManageTrials) {
      await dispatch(fetchTrialPolicies({ per_page: 100 })).unwrap().catch(() => ({ data: [] }));
    }
    return { pricingOptionsResponse };
  }, [appliedSubscriberFilters, canManageCoupons, canManageTrials, canViewSubscribers, dispatch, subscriberPage]);

  const applySubscriptions = useCallback(({ pricingOptionsResponse }) => {
    setPricingOptions(pricingOptionsResponse.data || { countries: [], currencies: [] });
  }, []);

  const refresh = useCallback(async () => {
    setLocalLoading(true);
    setLocalError('');
    try {
      applySubscriptions(await loadSubscriptions());
    } catch (cause) {
      setLocalError(typeof cause === 'string' ? cause : errorMessage(cause));
    } finally {
      setLocalLoading(false);
    }
  }, [applySubscriptions, loadSubscriptions]);

  useEffect(() => {
    if (!canView) return undefined;

    let active = true;
    loadSubscriptions()
      .then((result) => {
        if (active) {
          applySubscriptions(result);
          setLocalError('');
        }
      })
      .catch((cause) => {
        if (active) setLocalError(typeof cause === 'string' ? cause : errorMessage(cause));
      })
      .finally(() => {
        if (active) setLocalLoading(false);
      });
    return () => {
      active = false;
    };
  }, [applySubscriptions, canView, loadSubscriptions]);

  const save = planMethods.handleSubmit(async (data) => {
    setBusy(true); setLocalError(''); setNotice('');
    const values = {
      name: data.name.trim(),
      name_translations: {
        en: data.name.trim(),
        bn: (data.name_translations?.bn || '').trim(),
      },
      price: Number(data.price),
      level: Number(data.level),
      duration: data.duration,
      duration_value: Number(data.duration_value),
      trial_days: Number(data.trial_days || 0),
      description: data.description || '',
      status: data.status === 'true',
      regional_prices: data.regional_prices || [],
      limits: {
        device_limit: numberOrNull(data.device_limit),
        profile_limit: numberOrNull(data.profile_limit),
        simultaneous_streams: numberOrNull(data.simultaneous_streams),
        max_video_quality: numberOrNull(data.max_video_quality),
      },
    };
    try {
      if (editing?.id) await dispatch(updateSubscriptionPlan({ id: editing.id, payload: values })).unwrap();
      else await dispatch(createSubscriptionPlan(values)).unwrap();
      setEditing(null); setNotice(editing?.id ? 'Plan updated.' : 'Plan created.'); await refresh();
    } catch (cause) { setLocalError(errorMessage(cause)); }
    finally { setBusy(false); }
  });

  const archive = async (plan) => {
    if (!window.confirm(`Archive ${plan.name}? Existing subscribers keep their saved entitlement snapshot.`)) return;
    setBusy(true); setLocalError(''); setNotice('');
    try { await dispatch(archiveSubscriptionPlan(plan.id)).unwrap(); setNotice(`${plan.name} archived.`); await refresh(); }
    catch (cause) { setLocalError(errorMessage(cause)); }
    finally { setBusy(false); }
  };

  const runSimulation = simulationMethods.handleSubmit(async (data) => {
    setSimulationResult(null); setLocalError(''); setSimulating(true);
    try {
      const response = await dispatch(simulateSubscriptionEntitlements({
        plan_id: Number(data.plan_id),
        required_plan_level: Number(data.required_plan_level),
        profile_count: Number(data.profile_count),
        device_count: Number(data.device_count),
        stream_count: Number(data.stream_count),
        requested_video_quality: Number(data.requested_video_quality),
      })).unwrap();
      setSimulationResult(response.data);
    } catch (cause) { setLocalError(errorMessage(cause)); }
    finally { setSimulating(false); }
  });

  const saveCoupon = couponMethods.handleSubmit(async (data) => {
    setBusy(true); setLocalError(''); setNotice('');
    const values = {
      code: data.code.trim().toUpperCase(),
      discount: Number(data.discount),
      discount_type: data.discount_type,
      max_redemptions: numberOrNull(data.max_redemptions),
      per_user_limit: numberOrNull(data.per_user_limit),
      start_date: data.start_date || null,
      expire_date: data.expire_date || null,
      description: data.description || null,
      status: data.status === 'true',
      subscription_plan_ids: (data.subscription_plan_ids || []).filter(Boolean).map(Number),
    };
    try {
      if (editingCoupon?.id) await dispatch(updateCoupon({ id: editingCoupon.id, payload: values })).unwrap();
      else await dispatch(createCoupon(values)).unwrap();
      setEditingCoupon(null); setNotice(editingCoupon?.id ? 'Coupon updated.' : 'Coupon created.'); await refresh();
    } catch (cause) { setLocalError(errorMessage(cause)); }
    finally { setBusy(false); }
  });

  const archiveCoupon = async (coupon) => {
    if (!window.confirm(`Deactivate coupon ${coupon.code}? Existing redemptions remain recorded.`)) return;
    setBusy(true); setLocalError('');
    try { await dispatch(archiveCouponThunk(coupon.id)).unwrap(); setNotice(`${coupon.code} deactivated.`); await refresh(); }
    catch (cause) { setLocalError(errorMessage(cause)); }
    finally { setBusy(false); }
  };

  const openSubscriberDetail = async (subscriber) => {
    setSelectedSubscriber(subscriber);
    try {
      const response = await dispatch(fetchSubscriberDetail(subscriber.id)).unwrap();
      if (response?.data) setSelectedSubscriber(response.data);
    } catch {
      // Keep list row summary if detail endpoint is unavailable
    }
  };

  const confirmCancelAtPeriodEnd = async () => {
    if (!cancelTarget) return;
    setBusy(true); setLocalError(''); setNotice('');
    try {
      await dispatch(cancelSubscriptionAtPeriodEnd(cancelTarget.id)).unwrap();
      setNotice(`Subscription #${cancelTarget.id} scheduled for cancellation at period end.`);
      setCancelTarget(null);
      await refresh();
    } catch (cause) {
      setLocalError(errorMessage(cause));
    } finally {
      setBusy(false);
    }
  };

  const saveTrialPolicy = trialPolicyMethods.handleSubmit(async (data) => {
    if (!editingTrialPolicy) return;
    setBusy(true); setLocalError(''); setNotice('');
    const payload = {
      name: data.name.trim(),
      trial_days: Number(data.trial_days || 0),
      subscription_plan_id: data.subscription_plan_id ? Number(data.subscription_plan_id) : null,
      first_subscription_only: Boolean(data.first_subscription_only),
      status: Boolean(data.status),
      description: data.description || null,
    };
    try {
      if (editingTrialPolicy.id) await dispatch(updateTrialPolicy({ id: editingTrialPolicy.id, payload })).unwrap();
      else await dispatch(createTrialPolicy(payload)).unwrap();
      setEditingTrialPolicy(null);
      setNotice(editingTrialPolicy.id ? 'Trial policy updated.' : 'Trial policy created.');
      await refresh();
    } catch (cause) {
      setLocalError(errorMessage(cause));
    } finally {
      setBusy(false);
    }
  });

  const handleSubscriberFilter = subscriberFilterMethods.handleSubmit((data) => {
    setSubscriberPage(0);
    setAppliedSubscriberFilters({ ...data });
  });

  const showPaidTransactions = performance.some((plan) => plan.paid_transactions !== undefined);
  const showGrossRevenue = performance.some((plan) => plan.revenue_by_currency !== undefined);

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view subscriptions.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <RbacPageHeader
        title="Subscriptions"
        description="Manage plans, subscriber activity, coupons, trial policies, and entitlement rules."
        action={
          activeSection === 'plans' && canCreate ? (
            <Button variant="contained" onClick={() => { planMethods.reset(emptyPlan); setEditing({ ...emptyPlan }); }}>Create plan</Button>
          ) : activeSection === 'coupons' && canManageCoupons ? (
            <Button variant="contained" onClick={() => { couponMethods.reset(emptyCoupon); setEditingCoupon({ ...emptyCoupon }); }}>Create coupon</Button>
          ) : activeSection === 'trials' && canManageTrials ? (
            <Button variant="contained" onClick={() => { trialPolicyMethods.reset(emptyTrialPolicy); setEditingTrialPolicy({ ...emptyTrialPolicy }); }}>Create trial policy</Button>
          ) : null
        }
      />
      <Stack spacing={2}>
        <SectionAnalyticsSummary domain="subscriptions" />
        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success">{notice}</Alert>}
        <Card sx={{ px: 1 }}>
          <Tabs value={activeSection} onChange={handleSectionChange} variant="scrollable" allowScrollButtonsMobile aria-label="Subscription management sections">
            <Tab value="plans" label="Plans" />
            {canViewSubscribers && <Tab value="subscribers" label="Subscribers" />}
            <Tab value="performance" label="Performance" />
            {canManageCoupons && <Tab value="coupons" label="Coupons" />}
            {canManageTrials && <Tab value="trials" label="Trial policies" />}
            <Tab value="entitlements" label="Entitlement simulator" />
          </Tabs>
        </Card>
        {activeSection === 'plans' && <>
        <Alert severity="info">Plan changes apply after payment verification. Existing subscriber entitlements remain unchanged.</Alert>
        <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Plans</Typography>
          {loading || plans.length > 0 ? (
            <Table size="small"><TableHead><TableRow><TableCell>Name</TableCell><TableCell>Base price</TableCell><TableCell>Regional prices</TableCell><TableCell>Billing</TableCell><TableCell>Level</TableCell><TableCell>Subscribers</TableCell><TableCell>Status</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
              <TableBody>{loading ? <TableSkeletonRows columns={8} rows={5} hasAction statusCol={6} /> : plans.map((plan) => <TableRow key={plan.id} hover>
                <TableCell><Typography variant="subtitle2">{plan.name_translations?.en || plan.name}</Typography>{plan.name_translations?.bn && <Typography variant="caption" color="text.secondary" display="block">{plan.name_translations.bn}</Typography>}<Typography variant="caption" color="text.secondary">{plan.identifier}</Typography></TableCell>
                <TableCell>{plan.price}</TableCell><TableCell>{plan.regional_prices?.length || 0} countries</TableCell><TableCell>{plan.duration_value} {plan.duration}{plan.duration_value === 1 ? '' : 's'}</TableCell><TableCell>{plan.level}</TableCell><TableCell>{plan.subscriptions_count ?? 0}</TableCell><TableCell>{plan.status ? 'Active' : 'Archived'}</TableCell>
                <TableCell align="right"><RowActionsMenu><Stack direction="row" justifyContent="flex-end" spacing={1}><ActionButton action="analytics" onClick={() => setAnalyticsPlan(plan)}>Analytics</ActionButton>{canUpdate && <ActionButton action="edit" onClick={() => { const nextPlan = { name: plan.name_translations?.en ?? plan.name ?? '', name_translations: { bn: plan.name_translations?.bn ?? '' }, price: plan.price ?? '', level: Number(plan.level ?? 1), duration: plan.duration ?? 'month', duration_value: Number(plan.duration_value ?? 1), trial_days: Number(plan.trial_days ?? 0), device_limit: plan.entitlements?.['device-limit'] ?? '', profile_limit: plan.entitlements?.['profile-limit'] ?? '', simultaneous_streams: plan.entitlements?.['simultaneous-streams'] ?? '', max_video_quality: plan.entitlements?.['max-video-quality'] != null ? String(plan.entitlements['max-video-quality']) : '', description: plan.description ?? '', status: plan.status ? 'true' : 'false', regional_prices: plan.regional_prices || [] }; planMethods.reset(nextPlan); setEditing({ ...plan }); }}>Edit</ActionButton>}{canArchive && Boolean(plan.status) && <ActionButton action="archive" disabled={busy} onClick={() => archive(plan)}>Archive</ActionButton>}</Stack></RowActionsMenu></TableCell>
              </TableRow>)}</TableBody>
            </Table>
          ) : <Typography color="text.secondary">No plans found.</Typography>}
        </CardContent></Card>
        </>}
        {activeSection === 'subscribers' && canViewSubscribers && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Subscribers</Typography>
          <Form methods={subscriberFilterMethods} onSubmit={handleSubscriberFilter}>
            <Grid container spacing={1.5} sx={{ mb: 2 }}>
              <Grid item xs={12} md={3}>
                <Field.Text name="search" size="small" label="Search email or user ID" />
              </Grid>
              <Grid item xs={6} md={2}>
                <Field.Select name="status" size="small" label="Status">
                  <MenuItem value="">All</MenuItem>
                  {['active', 'trialing', 'cancelled', 'expired', 'past_due'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}
                </Field.Select>
              </Grid>
              <Grid item xs={6} md={2}>
                <Field.Select name="lifecycle" size="small" label="Lifecycle">
                  <MenuItem value="">All lifecycle states</MenuItem>
                  <MenuItem value="active">Active paid</MenuItem>
                  <MenuItem value="expiring_7_days">Expires within 7 days</MenuItem>
                  <MenuItem value="expired">Expired access</MenuItem>
                  <MenuItem value="trial">Current trials</MenuItem>
                </Field.Select>
              </Grid>
              <Grid item xs={6} md={2}>
                <Field.Select name="plan_id" size="small" label="Plan">
                  <MenuItem value="">All plans</MenuItem>
                  {plans.map((plan) => <MenuItem key={plan.id} value={String(plan.id)}>{plan.name_translations?.en || plan.name}</MenuItem>)}
                </Field.Select>
              </Grid>
              <Grid item xs={6} md={2}>
                <Field.DatePicker name="from" size="small" label="Created from" valueFormat="YYYY-MM-DD" />
              </Grid>
              <Grid item xs={6} md={2}>
                <Field.DatePicker name="to" size="small" label="Created through" valueFormat="YYYY-MM-DD" />
              </Grid>
              <Grid item xs={12} md={1}>
                <Button type="submit" variant="contained" fullWidth sx={{ height: 40 }}>Filter</Button>
              </Grid>
            </Grid>
          </Form>
          {loading || subscribers.length > 0 ? (
            <>
              <Table size="small"><TableHead><TableRow><TableCell>Account</TableCell><TableCell>Plan</TableCell><TableCell>Status</TableCell><TableCell>Started</TableCell><TableCell>Expires</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
                <TableBody>{loading ? <TableSkeletonRows columns={6} rows={5} hasAction statusCol={2} /> : subscribers.map((subscriber) => <TableRow key={subscriber.id} hover>
                  <TableCell>#{subscriber.user_id}{subscriber.email && <Typography variant="caption" color="text.secondary" display="block">{subscriber.email}</Typography>}</TableCell>
                  <TableCell>{subscriber.name}</TableCell>
                  <TableCell>
                    <StatusChip status={subscriber.status} />
                    {subscriber.cancel_at_period_end && <StatusChip status="scheduled_change" label="Cancels at period end" sx={{ ml: 0.75 }} />}
                  </TableCell>
                  <TableCell>{subscriber.start_date ? new Date(subscriber.start_date).toLocaleDateString() : '—'}</TableCell>
                  <TableCell>{subscriber.end_date ? new Date(subscriber.end_date).toLocaleDateString() : '—'}</TableCell>
                  <TableCell align="right"><RowActionsMenu>
                    <Stack direction="row" justifyContent="flex-end" spacing={1}>
                      <ActionButton action="details" onClick={() => openSubscriberDetail(subscriber)}>Details</ActionButton>
                      {subscriber.status === 'active' && !subscriber.cancel_at_period_end && (
                        <ActionButton action="cancel" disabled={busy} onClick={() => setCancelTarget(subscriber)}>Cancel at period end</ActionButton>
                      )}
                    </Stack>
                  </RowActionsMenu></TableCell>
                </TableRow>)}</TableBody>
              </Table>
              <TablePagination
                component="div"
                count={subscriberMeta.total || subscribers.length}
                page={subscriberPage}
                rowsPerPage={subscriberMeta.per_page || 25}
                rowsPerPageOptions={[25]}
                onPageChange={(_, nextPage) => setSubscriberPage(nextPage)}
              />
            </>
          ) : <Typography color="text.secondary">No subscriber records found.</Typography>}
        </CardContent></Card>}
        {activeSection === 'performance' && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Plan comparison and performance</Typography>
          {loading || performance.length > 0 ? <Table size="small"><TableHead><TableRow><TableCell>Plan</TableCell><TableCell>Price</TableCell><TableCell>Entitlement level</TableCell><TableCell>Active subscribers</TableCell>{showPaidTransactions && <TableCell>Paid transactions</TableCell>}{showGrossRevenue && <TableCell>Gross revenue</TableCell>}</TableRow></TableHead>
            <TableBody>{loading ? <TableSkeletonRows columns={4 + (showPaidTransactions ? 1 : 0) + (showGrossRevenue ? 1 : 0)} rows={5} hasAction={false} /> : performance.map((plan) => <TableRow key={plan.id}><TableCell>{plan.name}</TableCell><TableCell>{plan.price} / {plan.duration_value} {plan.duration}</TableCell><TableCell>{plan.level}</TableCell><TableCell>{plan.active_subscribers}</TableCell>{showPaidTransactions && <TableCell>{plan.paid_transactions}</TableCell>}{showGrossRevenue && <TableCell>{Object.entries(plan.revenue_by_currency || {}).map(([currency, amount]) => `${currency}: ${amount}`).join(' · ') || '—'}</TableCell>}</TableRow>)}</TableBody>
          </Table> : <Typography color="text.secondary">No subscription performance data yet.</Typography>}
          <Typography variant="caption" color="text.secondary" display="block" sx={{ mt: 1 }}>Amounts are grouped by recorded transaction currency. Older transactions without a stored currency are labeled UNRECORDED; no conversion is applied.</Typography>
        </CardContent></Card>}
        {activeSection === 'coupons' && canManageCoupons && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Coupons</Typography>
          {loading || coupons.length > 0 ? <Table size="small"><TableHead><TableRow><TableCell>Code</TableCell><TableCell>Discount</TableCell><TableCell>Plans</TableCell><TableCell>Uses / cap</TableCell><TableCell>Status</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={6} rows={5} hasAction statusCol={4} /> : coupons.map((coupon) => <TableRow key={coupon.id}><TableCell>{coupon.code}</TableCell><TableCell>{coupon.discount_type === 'percentage' ? `${coupon.discount}%` : coupon.discount}</TableCell><TableCell>{(coupon.subscription_plans || []).map((plan) => plan.name).join(', ')}</TableCell><TableCell>{coupon.redemptions_count ?? 0} / {coupon.max_redemptions ?? '∞'}<Typography display="block" variant="caption" color="text.secondary">{coupon.pending_reservations_count ?? 0} reserved · {coupon.per_user_limit ?? '∞'} per account</Typography></TableCell><TableCell>{coupon.status ? 'Active' : 'Inactive'}</TableCell><TableCell align="right"><RowActionsMenu><Stack direction="row" justifyContent="flex-end" spacing={0.5}><ActionButton action="edit" onClick={() => { couponMethods.reset({ code: coupon.code ?? '', discount: coupon.discount ?? '', discount_type: coupon.discount_type ?? 'percentage', max_redemptions: coupon.max_redemptions ?? '', per_user_limit: coupon.per_user_limit ?? '', subscription_plan_ids: (coupon.subscription_plans || []).map((plan) => String(plan.id)), start_date: coupon.start_date?.slice?.(0, 10) ?? '', expire_date: coupon.expire_date?.slice?.(0, 10) ?? '', description: coupon.description ?? '', status: coupon.status ? 'true' : 'false' }); setEditingCoupon({ ...coupon }); }}>Edit</ActionButton>{Boolean(coupon.status) && <ActionButton action="disable" disabled={busy} onClick={() => archiveCoupon(coupon)}>Deactivate</ActionButton>}</Stack></RowActionsMenu></TableCell></TableRow>)}</TableBody></Table> : <Typography color="text.secondary">No coupons found.</Typography>}
        </CardContent></Card>}
        {activeSection === 'trials' && canManageTrials && <Card><CardContent>
          <Typography variant="h6" sx={{ mb: 2 }}>Trial policies</Typography>
          {loading || trialPolicies.length > 0 ? (
            <Table size="small">
              <TableHead><TableRow><TableCell>Policy</TableCell><TableCell>Trial days</TableCell><TableCell>Plan</TableCell><TableCell>Eligibility</TableCell><TableCell>Status</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
              <TableBody>
                {loading ? <TableSkeletonRows columns={6} rows={5} hasAction statusCol={4} /> : trialPolicies.map((policy) => (
                  <TableRow key={policy.id}>
                    <TableCell><Typography variant="subtitle2">{policy.name}</Typography>{policy.description && <Typography variant="caption" color="text.secondary">{policy.description}</Typography>}</TableCell>
                    <TableCell>{policy.trial_days} days</TableCell>
                    <TableCell>{policy.plan_name || plans.find((p) => Number(p.id) === Number(policy.subscription_plan_id))?.name || 'All plans'}</TableCell>
                    <TableCell>{policy.first_subscription_only ? 'First subscription only' : 'All eligible accounts'}</TableCell>
                    <TableCell><StatusChip status={policy.status ? 'active' : 'inactive'} /></TableCell>
                    <TableCell align="right"><RowActionsMenu><ActionButton action="edit" onClick={() => { trialPolicyMethods.reset({ name: policy.name ?? '', trial_days: Number(policy.trial_days ?? 7), subscription_plan_id: policy.subscription_plan_id ? String(policy.subscription_plan_id) : '', description: policy.description ?? '', first_subscription_only: Boolean(policy.first_subscription_only), status: Boolean(policy.status) }); setEditingTrialPolicy({ ...policy }); }}>Edit</ActionButton></RowActionsMenu></TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          ) : <Typography color="text.secondary">No trial policies configured.</Typography>}
        </CardContent></Card>}
        {activeSection === 'entitlements' && <Card><CardContent sx={{ p: { xs: 2, md: 3 } }}>
          <Stack spacing={0.5} sx={{ mb: 2.5 }}>
            <Typography variant="h6">Entitlement simulator</Typography>
            <Typography variant="body2" color="text.secondary">Check whether a plan can satisfy a member’s access and playback requirements.</Typography>
          </Stack>
          <Form methods={simulationMethods} onSubmit={runSimulation}>
            <Stack spacing={2.5}>
              <Grid container spacing={2}>
                <Grid item xs={12} sm={6} md={4}>
                  <Field.Select name="plan_id" label="Plan to test">
                    {plans.map((plan) => <MenuItem key={plan.id} value={String(plan.id)}>{plan.name_translations?.en || plan.name}</MenuItem>)}
                  </Field.Select>
                </Grid>
                {[
                  { key: 'required_plan_level', label: 'Required plan level', min: 0 },
                  { key: 'profile_count', label: 'Profiles needed', min: 1 },
                  { key: 'device_count', label: 'Devices needed', min: 1 },
                  { key: 'stream_count', label: 'Concurrent streams', min: 1 },
                ].map(({ key, label, min }) => (
                  <Grid item xs={6} sm={3} md={2} key={key}>
                    <Field.Text name={key} type="number" label={label} inputProps={{ min }} />
                  </Grid>
                ))}
              </Grid>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} alignItems={{ sm: 'center' }} justifyContent="space-between" sx={{ pt: 2, borderTop: 1, borderColor: 'divider' }}>
                <Field.Select name="requested_video_quality" label="Requested video quality" fullWidth={false} sx={{ width: { xs: '100%', sm: 260 } }}>
                  {[480, 720, 1080, 1440, 2160].map((quality) => <MenuItem key={quality} value={String(quality)}>{quality}p</MenuItem>)}
                </Field.Select>
                <Button type="submit" variant="contained" startIcon={<Iconify icon="solar:play-bold" />} disabled={simulating || loading || plans.length === 0 || !watchedSimulationPlanId} sx={{ minWidth: 156, minHeight: 44 }}>
                  {simulating ? 'Checking…' : 'Run simulation'}
                </Button>
              </Stack>
            </Stack>
          </Form>
          {simulationResult && <Alert sx={{ mt: 2.5 }} severity={simulationResult.eligible ? 'success' : 'warning'}>
            <Stack spacing={1}>
              <Typography variant="subtitle2">{simulationResult.eligible ? 'This plan meets the requested entitlements' : 'This plan does not meet all requirements'}</Typography>
              <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap">
                {Object.entries(simulationResult.checks).map(([key, value]) => <Typography key={key} variant="caption" sx={{ px: 1, py: 0.5, borderRadius: 1, bgcolor: 'background.paper', textTransform: 'capitalize' }}>{key.replaceAll('_', ' ')} · {value ? 'Pass' : 'Fail'}</Typography>)}
              </Stack>
            </Stack>
          </Alert>}
        </CardContent></Card>}
      </Stack>
      <Dialog
        open={Boolean(editing)}
        onClose={() => !busy && setEditing(null)}
        fullWidth
        maxWidth="md"
        sx={{
          '& .MuiDialog-paper': { maxHeight: 'calc(100% - 32px)' },
          '& .MuiDialogContent-root .MuiInputBase-input, & .MuiDialogContent-root .MuiSelect-select': {
            color: 'text.primary',
            WebkitTextFillColor: 'currentColor',
          },
          '& .MuiDialogContent-root .MuiInputLabel-root': { color: 'text.secondary' },
          '& .MuiDialogContent-root .MuiOutlinedInput-notchedOutline': { borderColor: 'divider' },
        }}
      >
        <Form methods={planMethods} onSubmit={save}>
          <DialogTitle sx={{ pb: 1}}>{editing?.id ? 'Edit plan' : 'Create subscription plan'}</DialogTitle>
          <DialogContent dividers sx={{ py: 2.5 }}>
            <Stack spacing={3}>
              <Box>
                <Typography variant="subtitle2" sx={{ mb: 1.5 }}>Plan details</Typography>
                <Grid container spacing={2}>
                  <Grid item xs={12} sm={6}><Field.Text name="name" label="Plan name (English) *" inputProps={{ maxLength: 120 }} /></Grid>
                  <Grid item xs={12} sm={6}><Field.Text name="name_translations.bn" label="Plan name (বাংলা)" inputProps={{ maxLength: 120 }} /></Grid>
                  <Grid item xs={12} sm={6}><Field.Text name="price" label="Base price *" type="number" inputProps={{ min: 0, step: '0.01' }} /></Grid>
                  <Grid item xs={12} sm={6}><Field.Text name="level" label="Entitlement level *" type="number" inputProps={{ min: 0 }} /></Grid>
                </Grid>
              </Box>

              <Box sx={{ p: 2, border: 1, borderColor: 'divider', borderRadius: 1.5 }}>
                <Stack spacing={1.5}>
                  <Stack direction={{ xs: 'column', sm: 'row' }} alignItems={{ sm: 'center' }} justifyContent="space-between" gap={1}>
                    <Typography variant="subtitle2">Regional price overrides</Typography>
                    <Button size="small" onClick={() => appendRegionalPrice({ country_code: '', currency_code: pricingOptions.currencies[0]?.code || '', amount: '' })}>Add country price</Button>
                  </Stack>
                  <Typography variant="body2" color="text.secondary">With no overrides, checkout uses the base price and primary currency. Once overrides exist, checkout requires a trusted edge country and an exact country price.</Typography>
                  {regionalPriceFields.map((fieldItem, index) => {
                    const currentRow = watchedRegionalPrices[index] || {};
                    return (
                      <Stack key={fieldItem.id} direction={{ xs: 'column', md: 'row' }} spacing={1.5} alignItems={{ md: 'center' }}>
                        <Field.Select name={`regional_prices.${index}.country_code`} label="Country">
                          {pricingOptions.countries.filter((country) => country.code === currentRow.country_code || !watchedRegionalPrices.some((row, rowIndex) => rowIndex !== index && row.country_code === country.code)).map((country) => <MenuItem key={country.code} value={country.code}>{country.name} ({country.code})</MenuItem>)}
                        </Field.Select>
                        <Field.Select name={`regional_prices.${index}.currency_code`} label="Currency">
                          {pricingOptions.currencies.map((currency) => <MenuItem key={currency.code} value={currency.code}>{currency.name} ({currency.code})</MenuItem>)}
                        </Field.Select>
                        <Field.Text name={`regional_prices.${index}.amount`} label="Amount" type="number" inputProps={{ min: 0, step: pricingOptions.currencies.find((currency) => currency.code === currentRow.currency_code)?.decimal_places === 0 ? '1' : '0.01' }} />
                        <Button color="error" onClick={() => removeRegionalPrice(index)}>Remove</Button>
                      </Stack>
                    );
                  })}
                </Stack>
              </Box>

              <Box>
                <Typography variant="subtitle2" sx={{ mb: 1.5 }}>Billing and trial</Typography>
                <Grid container spacing={2}>
                  <Grid item xs={12} sm={4}><Field.Text name="duration_value" label="Duration count *" type="number" inputProps={{ min: 1, max: 120 }} /></Grid>
                  <Grid item xs={12} sm={4}><Field.Select name="duration" label="Billing period">{['day', 'week', 'month', 'year'].map((value) => <MenuItem key={value} value={value}>{value}</MenuItem>)}</Field.Select></Grid>
                  {canManageTrials && <Grid item xs={12} sm={4}><Field.Text name="trial_days" label="Free trial days" type="number" inputProps={{ min: 0, max: 90 }} /></Grid>}
                </Grid>
              </Box>

              <Box>
                <Typography variant="subtitle2" sx={{ mb: 1.5 }}>Entitlement limits</Typography>
                <Grid container spacing={2}>
                  <Grid item xs={12} sm={4}><Field.Text name="device_limit" label="Registered devices" type="number" inputProps={{ min: 1, max: 100 }} /></Grid>
                  <Grid item xs={12} sm={4}><Field.Text name="profile_limit" label="Profiles" type="number" inputProps={{ min: 1, max: 50 }} /></Grid>
                  <Grid item xs={12} sm={4}><Field.Text name="simultaneous_streams" label="Concurrent streams" type="number" inputProps={{ min: 1, max: 10 }} /></Grid>
                  <Grid item xs={12}><Field.Select name="max_video_quality" label="Maximum playback quality"><MenuItem value="">Unrestricted</MenuItem>{[480, 720, 1080, 1440, 2160].map((quality) => <MenuItem key={quality} value={String(quality)}>{quality}p</MenuItem>)}</Field.Select></Grid>
                </Grid>
              </Box>

              <Field.Text name="description" label="Description" multiline minRows={3} />
              {!editing?.id && <Field.Select name="status" label="Status"><MenuItem value="true">Active</MenuItem><MenuItem value="false">Draft</MenuItem></Field.Select>}
            </Stack>
          </DialogContent>
          <DialogActions><Button onClick={() => setEditing(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button></DialogActions>
        </Form>
      </Dialog>
      <Dialog open={Boolean(editingCoupon)} onClose={() => !busy && setEditingCoupon(null)} fullWidth maxWidth="sm">
        <Form methods={couponMethods} onSubmit={saveCoupon}>
          <DialogTitle>{editingCoupon?.id ? 'Edit coupon' : 'Create coupon'}</DialogTitle>
          <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
            <Field.Text name="code" label="Coupon code *" inputProps={{ maxLength: 64 }} />
            <Stack direction="row" spacing={2}>
              <Field.Select name="discount_type" label="Discount type"><MenuItem value="percentage">Percentage</MenuItem><MenuItem value="fixed">Fixed amount</MenuItem></Field.Select>
              <Field.Text name="discount" label="Discount *" type="number" fullWidth={false} inputProps={{ min: 0, step: '0.01' }} />
            </Stack>
            <Stack direction="row" spacing={2}>
              <Field.Text name="max_redemptions" label="Total uses (blank is unlimited)" type="number" inputProps={{ min: 1, max: 10000000 }} />
              <Field.Text name="per_user_limit" label="Uses per account (blank is unlimited)" type="number" inputProps={{ min: 1, max: 1000 }} />
            </Stack>
            <Field.MultiSelect
              name="subscription_plan_ids"
              label="Eligible plans *"
              checkbox
              chip
              options={plans.filter((plan) => plan.status).map((plan) => ({
                value: String(plan.id),
                label: `${plan.name_translations?.en || plan.name}${plan.name_translations?.bn ? ` (${plan.name_translations.bn})` : ''}`,
              }))}
            />
            <Stack direction="row" spacing={2}>
              <Field.DatePicker name="start_date" label="Starts" valueFormat="YYYY-MM-DD" />
              <Field.DatePicker name="expire_date" label="Expires" valueFormat="YYYY-MM-DD" />
            </Stack>
            <Field.Text name="description" label="Description" multiline minRows={2} />
            <Field.Select name="status" label="Status"><MenuItem value="true">Active</MenuItem><MenuItem value="false">Inactive</MenuItem></Field.Select>
          </Stack></DialogContent>
          <DialogActions><Button onClick={() => setEditingCoupon(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button></DialogActions>
        </Form>
      </Dialog>
      <Dialog open={Boolean(cancelTarget)} onClose={() => !busy && setCancelTarget(null)} maxWidth="xs" fullWidth>
        <DialogTitle>Cancel subscription at period end?</DialogTitle>
        <DialogContent>
          <Typography variant="body2">
            Subscriber #{cancelTarget?.user_id} ({cancelTarget?.name}) will retain access until {cancelTarget?.end_date ? new Date(cancelTarget.end_date).toLocaleDateString() : 'the end of the current billing period'} and will not be renewed.
          </Typography>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setCancelTarget(null)} disabled={busy}>Keep active</Button>
          <Button color="warning" variant="contained" disabled={busy} onClick={confirmCancelAtPeriodEnd}>
            {busy ? 'Scheduling…' : 'Cancel at period end'}
          </Button>
        </DialogActions>
      </Dialog>

      <Dialog open={Boolean(editingTrialPolicy)} onClose={() => !busy && setEditingTrialPolicy(null)} fullWidth maxWidth="sm">
        <Form methods={trialPolicyMethods} onSubmit={saveTrialPolicy}>
          <DialogTitle>{editingTrialPolicy?.id ? 'Edit trial policy' : 'Create trial policy'}</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Field.Text name="name" label="Policy name *" />
              <Field.Text name="trial_days" type="number" label="Trial days *" inputProps={{ min: 1, max: 90 }} />
              <Field.Select name="subscription_plan_id" label="Target plan (optional)">
                <MenuItem value="">All plans</MenuItem>
                {plans.map((plan) => <MenuItem key={plan.id} value={String(plan.id)}>{plan.name_translations?.en || plan.name}</MenuItem>)}
              </Field.Select>
              <Field.Text name="description" label="Description" multiline minRows={2} />
              <Field.Switch name="first_subscription_only" label="First subscription only" />
              <Field.Switch name="status" label="Active" />
            </Stack>
          </DialogContent>
          <DialogActions>
            <Button onClick={() => setEditingTrialPolicy(null)} disabled={busy}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={busy}>{busy ? 'Saving…' : 'Save'}</Button>
          </DialogActions>
        </Form>
      </Dialog>

      <Drawer anchor="right" open={Boolean(selectedSubscriber)} onClose={() => setSelectedSubscriber(null)}>
        <Box sx={{ width: { xs: 320, sm: 400 }, p: 3 }}>
          <Stack spacing={2}>
            <Stack direction="row" justifyContent="space-between" alignItems="center">
              <Typography variant="h6">Subscriber detail</Typography>
              <Button size="small" onClick={() => setSelectedSubscriber(null)}>Close</Button>
            </Stack>
            <Divider />
            {selectedSubscriber && (
              <Stack spacing={1.5}>
                {[
                  ['Subscription ID', `#${selectedSubscriber.id}`],
                  ['User ID', `#${selectedSubscriber.user_id}`],
                  ['Email', selectedSubscriber.email || selectedSubscriber.user?.email || '—'],
                  ['Plan', selectedSubscriber.name || selectedSubscriber.plan_name || '—'],
                  ['Status', selectedSubscriber.status || '—'],
                  ['Cancel at period end', selectedSubscriber.cancel_at_period_end ? 'Yes' : 'No'],
                  ['Started', selectedSubscriber.start_date ? new Date(selectedSubscriber.start_date).toLocaleString() : '—'],
                  ['Expires / Renews', selectedSubscriber.end_date ? new Date(selectedSubscriber.end_date).toLocaleString() : '—'],
                  ['Gateway / Payment', selectedSubscriber.payment_gateway || selectedSubscriber.gateway || '—'],
                  ['Amount', selectedSubscriber.amount != null ? `${selectedSubscriber.amount} ${selectedSubscriber.currency || ''}` : '—'],
                ].map(([label, value]) => (
                  <Box key={label}>
                    <Typography variant="caption" color="text.secondary">{label}</Typography>
                    <Typography variant="body2">{value}</Typography>
                  </Box>
                ))}
              </Stack>
            )}
          </Stack>
        </Box>
      </Drawer>

      <EntityAnalyticsDrawer
        open={Boolean(analyticsPlan)}
        onClose={() => setAnalyticsPlan(null)}
        entityType="plan"
        entityId={analyticsPlan?.id}
        title={analyticsPlan?.name_translations?.en || analyticsPlan?.name}
      />
    </DashboardContent>
  );
}
