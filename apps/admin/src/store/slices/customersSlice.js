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

export const fetchCustomerNotes = createAsyncThunk(
  'customers/fetchCustomerNotes',
  async (id, { rejectWithValue }) => {
    try {
      return await customersApi.notes(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load customer notes.'));
    }
  }
);

export const addCustomerNote = createAsyncThunk(
  'customers/addCustomerNote',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await customersApi.addNote(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The customer operation could not be completed.'));
    }
  }
);

export const setCustomerStatus = createAsyncThunk(
  'customers/setCustomerStatus',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await customersApi.setStatus(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The customer operation could not be completed.'));
    }
  }
);

export const sendCustomerPasswordReset = createAsyncThunk(
  'customers/sendCustomerPasswordReset',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await customersApi.sendPasswordReset(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The customer operation could not be completed.'));
    }
  }
);

export const updateCustomerAccount = createAsyncThunk(
  'customers/updateCustomerAccount',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await customersApi.update(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The customer operation could not be completed.'));
    }
  }
);

export const fetchSupportAssignees = createAsyncThunk(
  'customers/fetchSupportAssignees',
  async (_, { rejectWithValue }) => {
    try {
      return await supportApi.assignees();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load support assignees.'));
    }
  }
);

export const fetchSupportSlaPolicies = createAsyncThunk(
  'customers/fetchSupportSlaPolicies',
  async (_, { rejectWithValue }) => {
    try {
      return await supportApi.slaPolicies();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load SLA policies.'));
    }
  }
);

export const saveSupportSlaPolicy = createAsyncThunk(
  'customers/saveSupportSlaPolicy',
  async ({ category, priority, payload }, { rejectWithValue }) => {
    try {
      return await supportApi.saveSlaPolicy(category, priority, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const fetchSupportResponseTemplates = createAsyncThunk(
  'customers/fetchSupportResponseTemplates',
  async (_, { rejectWithValue }) => {
    try {
      return await supportApi.responseTemplates();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load response templates.'));
    }
  }
);

export const saveSupportResponseTemplate = createAsyncThunk(
  'customers/saveSupportResponseTemplate',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await supportApi.saveResponseTemplate(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const searchSupportCustomers = createAsyncThunk(
  'customers/searchSupportCustomers',
  async (query, { rejectWithValue }) => {
    try {
      return await supportApi.customers(query);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to search customers.'));
    }
  }
);

export const fetchSupportCustomer = createAsyncThunk(
  'customers/fetchSupportCustomer',
  async (id, { rejectWithValue }) => {
    try {
      return await supportApi.customer(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load customer details.'));
    }
  }
);

export const fetchSupportCustomerPayments = createAsyncThunk(
  'customers/fetchSupportCustomerPayments',
  async (id, { rejectWithValue }) => {
    try {
      return await supportApi.payments(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load customer payments.'));
    }
  }
);

export const fetchSupportCustomerDevices = createAsyncThunk(
  'customers/fetchSupportCustomerDevices',
  async (id, { rejectWithValue }) => {
    try {
      return await supportApi.devices(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load customer devices.'));
    }
  }
);

export const fetchSupportCustomerPlayback = createAsyncThunk(
  'customers/fetchSupportCustomerPlayback',
  async (id, { rejectWithValue }) => {
    try {
      return await supportApi.playback(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load customer playback diagnostics.'));
    }
  }
);

export const fetchSupportTicketDetail = createAsyncThunk(
  'customers/fetchSupportTicketDetail',
  async (id, { rejectWithValue }) => {
    try {
      return await supportApi.ticket(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load ticket details.'));
    }
  }
);

export const createSupportTicket = createAsyncThunk(
  'customers/createSupportTicket',
  async (payload, { rejectWithValue }) => {
    try {
      return await supportApi.createTicket(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const updateSupportTicket = createAsyncThunk(
  'customers/updateSupportTicket',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await supportApi.updateTicket(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const addSupportTicketNote = createAsyncThunk(
  'customers/addSupportTicketNote',
  async ({ id, note }, { rejectWithValue }) => {
    try {
      return await supportApi.addNote(id, note);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const logSupportFirstResponse = createAsyncThunk(
  'customers/logSupportFirstResponse',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await supportApi.logFirstResponse(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const escalateSupportTicket = createAsyncThunk(
  'customers/escalateSupportTicket',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await supportApi.escalate(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const replySupportTicket = createAsyncThunk(
  'customers/replySupportTicket',
  async ({ id, message }, { rejectWithValue }) => {
    try {
      return await supportApi.reply(id, message);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const uploadSupportAttachment = createAsyncThunk(
  'customers/uploadSupportAttachment',
  async ({ id, file }, { rejectWithValue }) => {
    try {
      return await supportApi.uploadAttachment(id, file);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const submitSupportSurvey = createAsyncThunk(
  'customers/submitSupportSurvey',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await supportApi.submitSurvey(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const escalateBreachedSupportSla = createAsyncThunk(
  'customers/escalateBreachedSupportSla',
  async (limit, { rejectWithValue }) => {
    try {
      return await supportApi.escalateBreachedSla(limit);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const revokeSupportDevice = createAsyncThunk(
  'customers/revokeSupportDevice',
  async ({ customerId, deviceId }, { rejectWithValue }) => {
    try {
      return await supportApi.revoke(customerId, deviceId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
    }
  }
);

export const revokeSupportPlaybackSession = createAsyncThunk(
  'customers/revokeSupportPlaybackSession',
  async ({ customerId, sessionId }, { rejectWithValue }) => {
    try {
      return await supportApi.revokePlaybackSession(customerId, sessionId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The support request could not be completed.'));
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
