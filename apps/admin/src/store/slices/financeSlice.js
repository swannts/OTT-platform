import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import { financeApi } from 'src/features/finance/finance.api';
import { accountingApi } from 'src/features/finance/accounting.api';
import { budgetsApi } from 'src/features/finance/budgets.api';
import { expenseClaimsApi } from 'src/features/finance/expenseClaims.api';
import { royaltiesApi } from 'src/features/finance/royalties.api';
import { attachAsyncCases, createResourceState, extractApiError } from '../utils';

export const fetchFinanceOverview = createAsyncThunk(
  'finance/fetchOverview',
  async (_, { rejectWithValue }) => {
    try {
      return await financeApi.overview();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load finance overview.'));
    }
  }
);

export const fetchFinanceTransactions = createAsyncThunk(
  'finance/fetchTransactions',
  async (params, { rejectWithValue }) => {
    try {
      return await financeApi.payments(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load finance transactions.'));
    }
  }
);

export const fetchFinanceRefunds = createAsyncThunk(
  'finance/fetchRefunds',
  async (params, { rejectWithValue }) => {
    try {
      return await financeApi.refunds(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load finance refunds.'));
    }
  }
);

export const fetchAccountingOverview = createAsyncThunk(
  'finance/fetchAccountingOverview',
  async (params, { rejectWithValue }) => {
    try {
      return await accountingApi.overview(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load accounting overview.'));
    }
  }
);

export const fetchBudgets = createAsyncThunk(
  'finance/fetchBudgets',
  async (params, { rejectWithValue }) => {
    try {
      return await budgetsApi.list(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load budgets.'));
    }
  }
);

export const fetchExpenseClaims = createAsyncThunk(
  'finance/fetchExpenseClaims',
  async (params = {}, { rejectWithValue }) => {
    try {
      return await expenseClaimsApi.list(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load expense claims.'));
    }
  }
);

export const fetchRoyaltiesOverview = createAsyncThunk(
  'finance/fetchRoyaltiesOverview',
  async (params = { page: 1 }, { rejectWithValue }) => {
    try {
      const [rules, statements, disputes] = await Promise.all([
        royaltiesApi.rules(params),
        royaltiesApi.statements(params),
        royaltiesApi.disputes(params),
      ]);
      return { rules, statements, disputes };
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load royalties overview.'));
    }
  }
);

const initialState = {
  overview: createResourceState(null),
  transactions: createResourceState(null),
  refunds: createResourceState(null),
  accounting: createResourceState(null),
  budgets: createResourceState(null),
  expenseClaims: createResourceState(null),
  royalties: createResourceState(null),
};

const financeSlice = createSlice({
  name: 'finance',
  initialState,
  reducers: {
    clearFinanceErrors(state) {
      Object.values(state).forEach((resource) => {
        if (resource && typeof resource === 'object' && 'error' in resource) {
          resource.error = '';
        }
      });
    },
    resetFinance() {
      return initialState;
    },
  },
  extraReducers: (builder) => {
    attachAsyncCases(builder, fetchFinanceOverview, 'overview');
    attachAsyncCases(builder, fetchFinanceTransactions, 'transactions');
    attachAsyncCases(builder, fetchFinanceRefunds, 'refunds');
    attachAsyncCases(builder, fetchAccountingOverview, 'accounting');
    attachAsyncCases(builder, fetchBudgets, 'budgets');
    attachAsyncCases(builder, fetchExpenseClaims, 'expenseClaims');
    attachAsyncCases(builder, fetchRoyaltiesOverview, 'royalties');
  },
});

export const { clearFinanceErrors, resetFinance } = financeSlice.actions;
export const selectFinance = (state) => state.finance;

export default financeSlice.reducer;
