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
