import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { cmsBlogsApi } from 'src/features/cms/cmsBlogs.api';
import { cmsFaqsApi } from 'src/features/cms/cmsFaqs.api';
import { cmsPagesApi } from 'src/features/cms/cmsPages.api';
import { notificationTemplatesApi } from 'src/features/notifications/notificationTemplates.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

export const fetchCmsPages = createAsyncThunk(
  'cms/fetchPages',
  async (params, { rejectWithValue }) => {
    try {
      return await cmsPagesApi.pages(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load CMS pages.'));
    }
  }
);

export const fetchCmsBlogs = createAsyncThunk(
  'cms/fetchBlogs',
  async (params, { rejectWithValue }) => {
    try {
      return await cmsBlogsApi.blogs(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load CMS blogs.'));
    }
  }
);

export const fetchCmsFaqs = createAsyncThunk(
  'cms/fetchFaqs',
  async (params, { rejectWithValue }) => {
    try {
      return await cmsFaqsApi.faqs(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load CMS FAQs.'));
    }
  }
);

export const fetchNotificationTemplates = createAsyncThunk(
  'cms/fetchNotificationTemplates',
  async (params, { rejectWithValue }) => {
    try {
      return await notificationTemplatesApi.list(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load notification templates.'));
    }
  }
);

const initialState = {
  pages: createResourceState(null),
  blogs: createResourceState(null),
  faqs: createResourceState(null),
  notificationTemplates: createResourceState(null),
};

const cmsSlice = createSlice({
  name: 'cms',
  initialState,
  reducers: {
    clearCmsErrors(state) {
      Object.keys(initialState).forEach((key) => {
        state[key].error = '';
      });
    },
    resetCms() {
      return initialState;
    },
  },
  extraReducers: (builder) => {
    attachAsyncCases(builder, fetchCmsPages, 'pages');
    attachAsyncCases(builder, fetchCmsBlogs, 'blogs');
    attachAsyncCases(builder, fetchCmsFaqs, 'faqs');
    attachAsyncCases(builder, fetchNotificationTemplates, 'notificationTemplates');
  },
});

export const { clearCmsErrors, resetCms } = cmsSlice.actions;
export const selectCms = (state) => state.cms;

export default cmsSlice.reducer;
