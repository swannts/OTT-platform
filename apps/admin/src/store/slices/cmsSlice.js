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

export const fetchCmsPageRevisions = createAsyncThunk(
  'cms/fetchPageRevisions',
  async (params, { rejectWithValue }) => {
    try {
      return await cmsPagesApi.revisions(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The CMS request could not be completed.'));
    }
  }
);

export const fetchCmsPageDetail = createAsyncThunk(
  'cms/fetchPageDetail',
  async (slug, { rejectWithValue }) => {
    try {
      return await cmsPagesApi.page(slug);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The CMS request could not be completed.'));
    }
  }
);

export const createCmsPageRevision = createAsyncThunk(
  'cms/createPageRevision',
  async (payload, { rejectWithValue }) => {
    try {
      return await cmsPagesApi.createRevision(payload);
    } catch (error) {
      const fieldErrors = error?.response?.data?.errors
        ? Object.values(error.response.data.errors).flat().join(' ')
        : '';
      return rejectWithValue(fieldErrors || extractApiError(error, 'The CMS request could not be completed.'));
    }
  }
);

export const updateCmsPageRevision = createAsyncThunk(
  'cms/updatePageRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await cmsPagesApi.updateRevision(id, payload);
    } catch (error) {
      const fieldErrors = error?.response?.data?.errors
        ? Object.values(error.response.data.errors).flat().join(' ')
        : '';
      return rejectWithValue(fieldErrors || extractApiError(error, 'The CMS request could not be completed.'));
    }
  }
);

export const submitCmsPageRevision = createAsyncThunk(
  'cms/submitPageRevision',
  async (id, { rejectWithValue }) => {
    try {
      return await cmsPagesApi.submit(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The CMS request could not be completed.'));
    }
  }
);

export const approveCmsPageRevision = createAsyncThunk(
  'cms/approvePageRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await cmsPagesApi.approve(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The CMS request could not be completed.'));
    }
  }
);

export const rejectCmsPageRevision = createAsyncThunk(
  'cms/rejectPageRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await cmsPagesApi.reject(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The CMS request could not be completed.'));
    }
  }
);

export const fetchCmsBlogRevisions = createAsyncThunk(
  'cms/fetchBlogRevisions',
  async (params, { rejectWithValue }) => {
    try {
      return await cmsBlogsApi.revisions(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The blog workflow could not be completed.'));
    }
  }
);

export const fetchCmsBlogDetail = createAsyncThunk(
  'cms/fetchBlogDetail',
  async (slug, { rejectWithValue }) => {
    try {
      return await cmsBlogsApi.blog(slug);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The blog workflow could not be completed.'));
    }
  }
);

export const fetchCmsBlogRevisionDetail = createAsyncThunk(
  'cms/fetchBlogRevisionDetail',
  async (id, { rejectWithValue }) => {
    try {
      return await cmsBlogsApi.revision(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The blog workflow could not be completed.'));
    }
  }
);

export const createCmsBlogRevision = createAsyncThunk(
  'cms/createBlogRevision',
  async (payload, { rejectWithValue }) => {
    try {
      return await cmsBlogsApi.createRevision(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The blog workflow could not be completed.'));
    }
  }
);

export const updateCmsBlogRevision = createAsyncThunk(
  'cms/updateBlogRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await cmsBlogsApi.updateRevision(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The blog workflow could not be completed.'));
    }
  }
);

export const submitCmsBlogRevision = createAsyncThunk(
  'cms/submitBlogRevision',
  async (id, { rejectWithValue }) => {
    try {
      return await cmsBlogsApi.submit(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The blog workflow could not be completed.'));
    }
  }
);

export const approveCmsBlogRevision = createAsyncThunk(
  'cms/approveBlogRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await cmsBlogsApi.approve(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The blog workflow could not be completed.'));
    }
  }
);

export const rejectCmsBlogRevision = createAsyncThunk(
  'cms/rejectBlogRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await cmsBlogsApi.reject(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The blog workflow could not be completed.'));
    }
  }
);

export const fetchCmsFaqRevisions = createAsyncThunk(
  'cms/fetchFaqRevisions',
  async (params, { rejectWithValue }) => {
    try {
      return await cmsFaqsApi.revisions(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The FAQ workflow could not be completed.'));
    }
  }
);

export const createCmsFaqRevision = createAsyncThunk(
  'cms/createFaqRevision',
  async (payload, { rejectWithValue }) => {
    try {
      return await cmsFaqsApi.createRevision(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The FAQ workflow could not be completed.'));
    }
  }
);

export const updateCmsFaqRevision = createAsyncThunk(
  'cms/updateFaqRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await cmsFaqsApi.updateRevision(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The FAQ workflow could not be completed.'));
    }
  }
);

export const submitCmsFaqRevision = createAsyncThunk(
  'cms/submitFaqRevision',
  async (id, { rejectWithValue }) => {
    try {
      return await cmsFaqsApi.submit(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The FAQ workflow could not be completed.'));
    }
  }
);

export const restoreCmsFaqRevisionAsDraft = createAsyncThunk(
  'cms/restoreFaqRevisionAsDraft',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await cmsFaqsApi.restoreAsDraft(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The FAQ workflow could not be completed.'));
    }
  }
);

export const approveCmsFaqRevision = createAsyncThunk(
  'cms/approveFaqRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await cmsFaqsApi.approve(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The FAQ workflow could not be completed.'));
    }
  }
);

export const rejectCmsFaqRevision = createAsyncThunk(
  'cms/rejectFaqRevision',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await cmsFaqsApi.reject(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The FAQ workflow could not be completed.'));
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
