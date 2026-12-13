import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { automationApi } from 'src/features/automation/automation.api';
import { notificationTemplatesApi } from 'src/features/notifications/notificationTemplates.api';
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

// Live TV thunks
export const createLiveTvSchedule = createAsyncThunk(
  'operations/createLiveTvSchedule',
  async (payload, { rejectWithValue }) => {
    try {
      return await rbacApi.createLiveTvSchedule(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The program could not be saved.'));
    }
  }
);

export const updateLiveTvChannel = createAsyncThunk(
  'operations/updateLiveTvChannel',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await rbacApi.updateLiveTvChannel(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Channel could not be saved.'));
    }
  }
);

export const createLiveTvChannel = createAsyncThunk(
  'operations/createLiveTvChannel',
  async (payload, { rejectWithValue }) => {
    try {
      return await rbacApi.createLiveTvChannel(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Channel could not be saved.'));
    }
  }
);

export const deleteLiveTvChannel = createAsyncThunk(
  'operations/deleteLiveTvChannel',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.deleteLiveTvChannel(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Channel could not be deleted.'));
    }
  }
);

export const probeLiveTvChannel = createAsyncThunk(
  'operations/probeLiveTvChannel',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.probeLiveTvChannel(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not probe channel stream.'));
    }
  }
);

export const fetchLiveTvProbeHistory = createAsyncThunk(
  'operations/fetchLiveTvProbeHistory',
  async ({ id, params }, { rejectWithValue }) => {
    try {
      return await rbacApi.liveTvProbeHistory(id, params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Could not load probe history.'));
    }
  }
);

export const updateLiveTvChannelStatus = createAsyncThunk(
  'operations/updateLiveTvChannelStatus',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await rbacApi.updateLiveTvChannelStatus(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Channel status could not be changed.'));
    }
  }
);

export const transitionLiveTvSchedule = createAsyncThunk(
  'operations/transitionLiveTvSchedule',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await rbacApi.transitionLiveTvSchedule(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Program status could not be changed.'));
    }
  }
);

// Technical Operations thunks
export const fetchOperationsHealth = createAsyncThunk(
  'operations/fetchOperationsHealth',
  async (_, { rejectWithValue }) => {
    try {
      return await rbacApi.operationsHealth();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load service health.'));
    }
  }
);

export const fetchOperationsLogs = createAsyncThunk(
  'operations/fetchOperationsLogs',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.operationsLogs(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load operations logs.'));
    }
  }
);

export const fetchOperationsJobs = createAsyncThunk(
  'operations/fetchOperationsJobs',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.operationsJobs(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load failed jobs.'));
    }
  }
);

export const fetchOperationsPlayback = createAsyncThunk(
  'operations/fetchOperationsPlayback',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.operationsPlayback(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load playback diagnostics.'));
    }
  }
);

export const fetchOperationsIncidents = createAsyncThunk(
  'operations/fetchOperationsIncidents',
  async (params, { rejectWithValue }) => {
    try {
      return await rbacApi.operationsIncidents(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load incidents.'));
    }
  }
);

export const createOperationsIncident = createAsyncThunk(
  'operations/createOperationsIncident',
  async (payload, { rejectWithValue }) => {
    try {
      return await rbacApi.createOperationsIncident(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create incident.'));
    }
  }
);

export const retryOperationsJob = createAsyncThunk(
  'operations/retryOperationsJob',
  async (id, { rejectWithValue }) => {
    try {
      return await rbacApi.retryOperationsJob(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to retry job.'));
    }
  }
);

export const updateOperationsIncident = createAsyncThunk(
  'operations/updateOperationsIncident',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await rbacApi.updateOperationsIncident(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update incident.'));
    }
  }
);

// Automation thunks
export const createAutomationRule = createAsyncThunk(
  'operations/createAutomationRule',
  async (payload, { rejectWithValue }) => {
    try {
      return await automationApi.createRule(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The automation request could not be completed.'));
    }
  }
);

export const setAutomationRuleStatus = createAsyncThunk(
  'operations/setAutomationRuleStatus',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await automationApi.setStatus(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The automation request could not be completed.'));
    }
  }
);

export const fetchAutomationRuleVersions = createAsyncThunk(
  'operations/fetchAutomationRuleVersions',
  async (id, { rejectWithValue }) => {
    try {
      return await automationApi.versions(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load rule version history.'));
    }
  }
);

export const retryAutomationExecution = createAsyncThunk(
  'operations/retryAutomationExecution',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await automationApi.retryExecution(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The automation request could not be completed.'));
    }
  }
);

// Notification template thunks
export const fetchNotificationTemplateDetail = createAsyncThunk(
  'operations/fetchNotificationTemplateDetail',
  async (id, { rejectWithValue }) => {
    try {
      return await notificationTemplatesApi.get(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load notification template.'));
    }
  }
);

export const updateNotificationTemplate = createAsyncThunk(
  'operations/updateNotificationTemplate',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await notificationTemplatesApi.update(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to save notification template.'));
    }
  }
);

// Admin tasks thunks
export const fetchTaskDepartments = createAsyncThunk(
  'operations/fetchTaskDepartments',
  async (_, { rejectWithValue }) => {
    try {
      return await tasksApi.departments();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load task departments.'));
    }
  }
);

export const fetchTaskDetail = createAsyncThunk(
  'operations/fetchTaskDetail',
  async (id, { rejectWithValue }) => {
    try {
      return await tasksApi.get(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load task details.'));
    }
  }
);

export const fetchTaskAssignees = createAsyncThunk(
  'operations/fetchTaskAssignees',
  async (params, { rejectWithValue }) => {
    try {
      return await tasksApi.assignees(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load task assignees.'));
    }
  }
);

export const createTaskRecurring = createAsyncThunk(
  'operations/createTaskRecurring',
  async (payload, { rejectWithValue }) => {
    try {
      return await tasksApi.createRecurring(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create recurring task schedule.'));
    }
  }
);

export const setTaskRecurringActive = createAsyncThunk(
  'operations/setTaskRecurringActive',
  async ({ id, isActive }, { rejectWithValue }) => {
    try {
      return await tasksApi.setRecurringActive(id, isActive);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update recurring task schedule.'));
    }
  }
);

export const createAdminTask = createAsyncThunk(
  'operations/createAdminTask',
  async (payload, { rejectWithValue }) => {
    try {
      return await tasksApi.create(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to create task.'));
    }
  }
);

export const updateAdminTask = createAsyncThunk(
  'operations/updateAdminTask',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await tasksApi.update(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update task.'));
    }
  }
);

export const bulkUpdateAdminTasks = createAsyncThunk(
  'operations/bulkUpdateAdminTasks',
  async (payload, { rejectWithValue }) => {
    try {
      return await tasksApi.bulkUpdate(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to bulk update tasks.'));
    }
  }
);

export const commentAdminTask = createAsyncThunk(
  'operations/commentAdminTask',
  async ({ id, comment }, { rejectWithValue }) => {
    try {
      return await tasksApi.comment(id, comment);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to add task comment.'));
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
