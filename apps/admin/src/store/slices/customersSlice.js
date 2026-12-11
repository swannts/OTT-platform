import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { customersApi } from 'src/features/customers/customers.api';
import { supportApi } from 'src/features/support/support.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

export const fetchCustomers = createAsyncThunk(
  'customers/fetchCustomers',
  async (params, { rejectWithValue }) => {
    try {
      return await customersApi.list(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load customers.'));
    }
  }
);

export const fetchCustomerDetail = createAsyncThunk(
  'customers/fetchCustomerDetail',
  async (id, { rejectWithValue }) => {
    try {
      return await customersApi.get(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load customer details.'));
    }
  }
);

export const fetchSupportOverview = createAsyncThunk(
  'customers/fetchSupportOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await supportApi.overview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load support overview.'));
    }
  }
);

export const fetchSupportTickets = createAsyncThunk(
  'customers/fetchSupportTickets',
  async (params = {}, { rejectWithValue }) => {
    try {
      return await supportApi.tickets(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load support tickets.'));
    }
  }
);

const initialState = {
  customers: createResourceState(null),
  customerDetail: createResourceState(null),
  supportOverview: createResourceState(null),
  supportTickets: createResourceState(null),
};

const customersSlice = createSlice({
  name: 'customers',
  initialState,
  reducers: {
    clearCustomersErrors(state) {
      Object.values(state).forEach((resource) => {
        if (resource && typeof resource === 'object' && 'error' in resource) {
          resource.error = '';
        }
      });
    },
    resetCustomers() {
      return initialState;
    },
  },
  extraReducers: (builder) => {
    attachAsyncCases(builder, fetchCustomers, 'customers');
    attachAsyncCases(builder, fetchCustomerDetail, 'customerDetail');
    attachAsyncCases(builder, fetchSupportOverview, 'supportOverview');
    attachAsyncCases(builder, fetchSupportTickets, 'supportTickets');
  },
});

export const { clearCustomersErrors, resetCustomers } = customersSlice.actions;
export const selectCustomers = (state) => state.customers;

export default customersSlice.reducer;
