import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { subscriptionsApi } from 'src/features/subscriptions/subscriptions.api';
import { subscriptionOpsApi } from 'src/features/subscriptions/subscriptionOps.api';
import { ppvApi } from 'src/features/ppv/ppv.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

export const fetchSubscriptionPlans = createAsyncThunk(
  'subscriptions/fetchPlans',
  async (params, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.plans(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load subscription plans.'));
    }
  }
);

export const fetchSubscribers = createAsyncThunk(
  'subscriptions/fetchSubscribers',
  async (params, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.subscribers(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load subscribers.'));
    }
  }
);

export const fetchSubscriptionPerformance = createAsyncThunk(
  'subscriptions/fetchPerformance',
  async (_, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.performance();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load subscription performance.'));
    }
  }
);

export const fetchCoupons = createAsyncThunk(
  'subscriptions/fetchCoupons',
  async (params, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.coupons(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load coupons.'));
    }
  }
);

export const fetchTrialPolicies = createAsyncThunk(
  'subscriptions/fetchTrialPolicies',
  async (params, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.trialPolicies(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load trial policies.'));
    }
  }
);

export const fetchSubscriptionAdjustments = createAsyncThunk(
  'subscriptions/fetchAdjustments',
  async (params, { rejectWithValue }) => {
    try {
      return await subscriptionOpsApi.adjustments(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load subscription adjustments.'));
    }
  }
);

export const fetchPpvOffers = createAsyncThunk(
  'subscriptions/fetchPpvOffers',
  async (params, { rejectWithValue }) => {
    try {
      return await ppvApi.offers(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load PPV offers.'));
    }
  }
);

export const requestSubscriptionAdjustment = createAsyncThunk(
  'subscriptions/requestAdjustment',
  async (payload, { rejectWithValue }) => {
    try {
      return await subscriptionOpsApi.requestAdjustment(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to submit adjustment.'));
    }
  }
);

export const revokeSubscriptionAdjustment = createAsyncThunk(
  'subscriptions/revokeAdjustment',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await subscriptionOpsApi.revokeAdjustment(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to process subscription adjustment.'));
    }
  }
);

export const reviewSubscriptionAdjustment = createAsyncThunk(
  'subscriptions/reviewAdjustment',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await subscriptionOpsApi.reviewAdjustment(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to process subscription adjustment.'));
    }
  }
);

export const reconcileCustomerEntitlements = createAsyncThunk(
  'subscriptions/reconcileCustomer',
  async (customerId, { rejectWithValue }) => {
    try {
      return await subscriptionOpsApi.reconcileCustomer(customerId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to reconcile customer entitlements.'));
    }
  }
);

export const fetchSubscriptionPricingOptions = createAsyncThunk(
  'subscriptions/fetchPricingOptions',
  async (_, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.pricingOptions();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load pricing options.'));
    }
  }
);

export const createSubscriptionPlan = createAsyncThunk(
  'subscriptions/createPlan',
  async (payload, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.createPlan(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The subscription request could not be completed.'));
    }
  }
);

export const updateSubscriptionPlan = createAsyncThunk(
  'subscriptions/updatePlan',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.updatePlan(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The subscription request could not be completed.'));
    }
  }
);

export const archiveSubscriptionPlan = createAsyncThunk(
  'subscriptions/archivePlan',
  async (id, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.archivePlan(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The subscription request could not be completed.'));
    }
  }
);

export const simulateSubscriptionEntitlements = createAsyncThunk(
  'subscriptions/simulate',
  async (payload, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.simulate(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The subscription request could not be completed.'));
    }
  }
);

export const createCoupon = createAsyncThunk(
  'subscriptions/createCoupon',
  async (payload, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.createCoupon(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The subscription request could not be completed.'));
    }
  }
);

export const updateCoupon = createAsyncThunk(
  'subscriptions/updateCoupon',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.updateCoupon(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The subscription request could not be completed.'));
    }
  }
);

export const archiveCoupon = createAsyncThunk(
  'subscriptions/archiveCoupon',
  async (id, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.archiveCoupon(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The subscription request could not be completed.'));
    }
  }
);

export const fetchSubscriberDetail = createAsyncThunk(
  'subscriptions/fetchSubscriberDetail',
  async (id, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.subscriber(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load subscriber details.'));
    }
  }
);

export const cancelSubscriptionAtPeriodEnd = createAsyncThunk(
  'subscriptions/cancelAtPeriodEnd',
  async (id, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.cancelAtPeriodEnd(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The subscription request could not be completed.'));
    }
  }
);

export const createTrialPolicy = createAsyncThunk(
  'subscriptions/createTrialPolicy',
  async (payload, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.createTrialPolicy(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The subscription request could not be completed.'));
    }
  }
);

export const updateTrialPolicy = createAsyncThunk(
  'subscriptions/updateTrialPolicy',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await subscriptionsApi.updateTrialPolicy(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The subscription request could not be completed.'));
    }
  }
);

const initialState = {
  plans: createResourceState(null),
  subscribers: createResourceState(null),
  performance: createResourceState(null),
  coupons: createResourceState(null),
  trialPolicies: createResourceState(null),
  adjustments: createResourceState(null),
  ppvOffers: createResourceState(null),
};

const subscriptionsSlice = createSlice({
  name: 'subscriptions',
  initialState,
  reducers: {
    clearSubscriptionsErrors(state) {
      Object.values(state).forEach((resource) => {
        if (resource && typeof resource === 'object' && 'error' in resource) {
          resource.error = '';
        }
      });
    },
    resetSubscriptions() {
      return initialState;
    },
  },
  extraReducers: (builder) => {
    attachAsyncCases(builder, fetchSubscriptionPlans, 'plans');
    attachAsyncCases(builder, fetchSubscribers, 'subscribers');
    attachAsyncCases(builder, fetchSubscriptionPerformance, 'performance');
    attachAsyncCases(builder, fetchCoupons, 'coupons');
    attachAsyncCases(builder, fetchTrialPolicies, 'trialPolicies');
    attachAsyncCases(builder, fetchSubscriptionAdjustments, 'adjustments');
    attachAsyncCases(builder, fetchPpvOffers, 'ppvOffers');
  },
});

export const { clearSubscriptionsErrors, resetSubscriptions } = subscriptionsSlice.actions;
export const selectSubscriptions = (state) => state.subscriptions;

export default subscriptionsSlice.reducer;
