import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { automationApi } from 'src/features/automation/automation.api';
import { rbacApi } from 'src/features/rbac/api/rbac.api';
import { tasksApi } from 'src/features/tasks/tasks.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

export const fetchAdminTasks = createAsyncThunk(
  'operations/fetchAdminTasks',
  async (params, { rejectWithValue }) => {
    try {
      return await tasksApi.list(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load admin tasks.'));
    }
  }
);

export const fetchTaskRecurring = createAsyncThunk(
  'operations/fetchTaskRecurring',
  async (_, { rejectWithValue }) => {
    try {
      return await tasksApi.recurring();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load recurring task schedules.'));
    }
  }
);

export const fetchAutomationOverview = createAsyncThunk(
  'operations/fetchAutomationOverview',
  async (params = {}, { rejectWithValue }) => {
    try {
      const { rulesParams = { per_page: 50 }, executionsParams = { per_page: 25 } } = params || {};
      const [rules, executions] = await Promise.all([
        automationApi.rules(rulesParams),
        automationApi.executions(executionsParams),
      ]);
      return { rules, executions };
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load automation overview.'));
    }
  }
);

export const fetchLiveTvOverview = createAsyncThunk(
  'operations/fetchLiveTvOverview',
  async (params = {}, { rejectWithValue }) => {
    try {
      const { scheduleParams = { per_page: 100 } } = params || {};
      const [channels, schedules, categories] = await Promise.all([
        rbacApi.liveTvChannels(),
        rbacApi.liveTvSchedules(scheduleParams),
        rbacApi.liveTvCategories(),
      ]);
      return { channels, schedules, categories };
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load Live TV operations overview.'));
    }
  }
);

export const fetchTechnicalOpsOverview = createAsyncThunk(
  'operations/fetchTechnicalOpsOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await rbacApi.operationsOverview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load technical operations overview.'));
    }
  }
);

const initialState = {
  tasks: createResourceState(null),
  taskRecurring: createResourceState(null),
  automationOverview: createResourceState(null),
  liveTvOverview: createResourceState(null),
  technicalOpsOverview: createResourceState(null),
};

const operationsSlice = createSlice({
  name: 'operations',
  initialState,
  reducers: {
    clearOperationsErrors(state) {
      Object.keys(initialState).forEach((key) => {
        state[key].error = '';
      });
    },
    resetOperations() {
      return initialState;
    },
  },
  extraReducers: (builder) => {
    attachAsyncCases(builder, fetchAdminTasks, 'tasks');
    attachAsyncCases(builder, fetchTaskRecurring, 'taskRecurring');
    attachAsyncCases(builder, fetchAutomationOverview, 'automationOverview');
    attachAsyncCases(builder, fetchLiveTvOverview, 'liveTvOverview');
    attachAsyncCases(builder, fetchTechnicalOpsOverview, 'technicalOpsOverview');
  },
});

export const { clearOperationsErrors, resetOperations } = operationsSlice.actions;
export const selectOperations = (state) => state.operations;

export default operationsSlice.reducer;
