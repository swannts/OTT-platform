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

export const createBudget = createAsyncThunk(
  'finance/createBudget',
  async (payload, { rejectWithValue }) => {
    try {
      return await budgetsApi.create(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The budget operation could not be completed.'));
    }
  }
);

export const reviewBudget = createAsyncThunk(
  'finance/reviewBudget',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await budgetsApi.review(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The budget operation could not be completed.'));
    }
  }
);

export const fetchExpenseClaimsSummary = createAsyncThunk(
  'finance/fetchExpenseClaimsSummary',
  async (_, { rejectWithValue }) => {
    try {
      return await expenseClaimsApi.summary();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The expense claim operation could not be completed.'));
    }
  }
);

export const createExpenseClaim = createAsyncThunk(
  'finance/createExpenseClaim',
  async (payload, { rejectWithValue }) => {
    try {
      return await expenseClaimsApi.create(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The expense claim operation could not be completed.'));
    }
  }
);

export const reviewExpenseClaim = createAsyncThunk(
  'finance/reviewExpenseClaim',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await expenseClaimsApi.review(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'The expense claim operation could not be completed.'));
    }
  }
);

export const fetchAccountingTaxRules = createAsyncThunk(
  'finance/fetchAccountingTaxRules',
  async (_, { rejectWithValue }) => {
    try {
      return await accountingApi.taxRules();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load tax rules.'));
    }
  }
);

export const fetchAccountingSettlements = createAsyncThunk(
  'finance/fetchAccountingSettlements',
  async (params, { rejectWithValue }) => {
    try {
      return await accountingApi.settlements(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load settlement batches.'));
    }
  }
);

export const fetchAccountingGlEntries = createAsyncThunk(
  'finance/fetchAccountingGlEntries',
  async (params, { rejectWithValue }) => {
    try {
      return await accountingApi.glEntries(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load general ledger entries.'));
    }
  }
);

export const fetchAccountingDocuments = createAsyncThunk(
  'finance/fetchAccountingDocuments',
  async (params, { rejectWithValue }) => {
    try {
      return await accountingApi.documents(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load accounting documents.'));
    }
  }
);

export const transitionAccountingPeriod = createAsyncThunk(
  'finance/transitionAccountingPeriod',
  async (payload, { rejectWithValue }) => {
    try {
      return await accountingApi.transitionPeriod(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Period update failed.'));
    }
  }
);

export const saveAccountingTaxRule = createAsyncThunk(
  'finance/saveAccountingTaxRule',
  async (payload, { rejectWithValue }) => {
    try {
      return await accountingApi.saveTaxRule(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to save tax rule.'));
    }
  }
);

export const storeAccountingDocument = createAsyncThunk(
  'finance/storeAccountingDocument',
  async (payload, { rejectWithValue }) => {
    try {
      return await accountingApi.storeDocument(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to create document.'));
    }
  }
);

export const exportAccountingGl = createAsyncThunk(
  'finance/exportAccountingGl',
  async (params, { rejectWithValue }) => {
    try {
      return await accountingApi.exportGl(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to export GL CSV.'));
    }
  }
);

export const postAccountingSettlement = createAsyncThunk(
  'finance/postAccountingSettlement',
  async (id, { rejectWithValue }) => {
    try {
      return await accountingApi.postSettlement(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to post settlement to GL.'));
    }
  }
);

export const reviewAccountingDocument = createAsyncThunk(
  'finance/reviewAccountingDocument',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await accountingApi.reviewDocument(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to review document.'));
    }
  }
);

export const settleAccountingDocument = createAsyncThunk(
  'finance/settleAccountingDocument',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await accountingApi.settleDocument(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to settle document.'));
    }
  }
);

export const fetchAccountingReconciliationReport = createAsyncThunk(
  'finance/fetchAccountingReconciliationReport',
  async (params, { rejectWithValue }) => {
    try {
      return await accountingApi.reconciliationReport(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to load reconciliation report.'));
    }
  }
);

export const saveAccountingPolicy = createAsyncThunk(
  'finance/saveAccountingPolicy',
  async (payload, { rejectWithValue }) => {
    try {
      return await accountingApi.savePolicy(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to save accounting policy.'));
    }
  }
);

export const reviewAccountingAdjustment = createAsyncThunk(
  'finance/reviewAccountingAdjustment',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await accountingApi.reviewAdjustment(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to approve adjustment.'));
    }
  }
);

export const fetchFinanceDisputes = createAsyncThunk(
  'finance/fetchDisputes',
  async (_, { rejectWithValue }) => {
    try {
      return await financeApi.disputes();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load disputes.'));
    }
  }
);

export const fetchFinanceFailedEvents = createAsyncThunk(
  'finance/fetchFailedEvents',
  async (_, { rejectWithValue }) => {
    try {
      return await financeApi.failedEvents();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load failed payment events.'));
    }
  }
);

export const fetchSslcommerzSettings = createAsyncThunk(
  'finance/fetchSslcommerzSettings',
  async (_, { rejectWithValue }) => {
    try {
      return await financeApi.sslcommerzSettings();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load SSLCOMMERZ settings.'));
    }
  }
);

export const updateSslcommerzSettings = createAsyncThunk(
  'finance/updateSslcommerzSettings',
  async (payload, { rejectWithValue }) => {
    try {
      return await financeApi.updateSslcommerzSettings(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to update SSLCOMMERZ settings.'));
    }
  }
);

export const fetchFinanceReconciliation = createAsyncThunk(
  'finance/fetchReconciliation',
  async (_, { rejectWithValue }) => {
    try {
      return await financeApi.reconciliation();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load reconciliation summary.'));
    }
  }
);

export const fetchFinanceReconciliationHistory = createAsyncThunk(
  'finance/fetchReconciliationHistory',
  async (_, { rejectWithValue }) => {
    try {
      return await financeApi.reconciliationHistory();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load reconciliation history.'));
    }
  }
);

export const fetchFinanceReport = createAsyncThunk(
  'finance/fetchReport',
  async (params = {}, { rejectWithValue }) => {
    try {
      return await financeApi.report(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load finance report.'));
    }
  }
);

export const fetchFinancePaymentDetail = createAsyncThunk(
  'finance/fetchPaymentDetail',
  async (id, { rejectWithValue }) => {
    try {
      return await financeApi.payment(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to load payment details.'));
    }
  }
);

export const requestFinanceRefund = createAsyncThunk(
  'finance/requestRefund',
  async (payload, { rejectWithValue }) => {
    try {
      return await financeApi.requestRefund(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to request refund.'));
    }
  }
);

export const reviewFinanceRefund = createAsyncThunk(
  'finance/reviewRefund',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await financeApi.reviewRefund(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to review refund.'));
    }
  }
);

export const executeFinanceRefund = createAsyncThunk(
  'finance/executeRefund',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await financeApi.executeRefund(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to execute refund.'));
    }
  }
);

export const reconcileFinancePayment = createAsyncThunk(
  'finance/reconcilePayment',
  async (id, { rejectWithValue }) => {
    try {
      return await financeApi.reconcilePayment(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to reconcile payment.'));
    }
  }
);

export const runFinanceBatchReconciliation = createAsyncThunk(
  'finance/runBatchReconciliation',
  async (_, { rejectWithValue }) => {
    try {
      return await financeApi.runBatchReconciliation();
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to run batch reconciliation.'));
    }
  }
);

export const fetchFinanceInvoice = createAsyncThunk(
  'finance/fetchInvoice',
  async (id, { rejectWithValue }) => {
    try {
      return await financeApi.invoice(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to download invoice.'));
    }
  }
);

export const exportFinancePayments = createAsyncThunk(
  'finance/exportPayments',
  async (params, { rejectWithValue }) => {
    try {
      return await financeApi.export(params);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to export payments.'));
    }
  }
);

export const fetchFinanceRefundStatus = createAsyncThunk(
  'finance/fetchRefundStatus',
  async (id, { rejectWithValue }) => {
    try {
      return await financeApi.refundStatus(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to check refund status.'));
    }
  }
);

export const reviewFinancePaymentRisk = createAsyncThunk(
  'finance/reviewPaymentRisk',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await financeApi.riskReview(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to submit risk review.'));
    }
  }
);

export const storeRoyaltyRule = createAsyncThunk(
  'finance/storeRoyaltyRule',
  async (payload, { rejectWithValue }) => {
    try {
      return await royaltiesApi.storeRule(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to create royalty rule.'));
    }
  }
);

export const approveRoyaltyRule = createAsyncThunk(
  'finance/approveRoyaltyRule',
  async (id, { rejectWithValue }) => {
    try {
      return await royaltiesApi.approveRule(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to approve royalty rule.'));
    }
  }
);

export const generateRoyaltyStatement = createAsyncThunk(
  'finance/generateRoyaltyStatement',
  async (payload, { rejectWithValue }) => {
    try {
      return await royaltiesApi.generateStatement(payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Unable to generate the statement for this period.'));
    }
  }
);

export const decideRoyaltyStatement = createAsyncThunk(
  'finance/decideRoyaltyStatement',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await royaltiesApi.decideStatement(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to update royalty statement.'));
    }
  }
);

export const resolveRoyaltyDispute = createAsyncThunk(
  'finance/resolveRoyaltyDispute',
  async ({ id, payload }, { rejectWithValue }) => {
    try {
      return await royaltiesApi.resolveDispute(id, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to resolve dispute.'));
    }
  }
);

export const fetchPartnerFinancialSummary = createAsyncThunk(
  'finance/fetchPartnerFinancialSummary',
  async (partnerId, { rejectWithValue }) => {
    try {
      return await royaltiesApi.partnerFinancialSummary(partnerId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to load partner financial summary.'));
    }
  }
);

export const storePartnerCommission = createAsyncThunk(
  'finance/storePartnerCommission',
  async ({ partnerId, payload }, { rejectWithValue }) => {
    try {
      return await royaltiesApi.storePartnerCommission(partnerId, payload);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to create partner commission.'));
    }
  }
);

export const approvePartnerCommission = createAsyncThunk(
  'finance/approvePartnerCommission',
  async (id, { rejectWithValue }) => {
    try {
      return await royaltiesApi.approvePartnerCommission(id);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to approve partner commission.'));
    }
  }
);

export const fetchAcquisitionCommercials = createAsyncThunk(
  'finance/fetchAcquisitionCommercials',
  async (opportunityId, { rejectWithValue }) => {
    try {
      return await royaltiesApi.getAcquisitionCommercials(opportunityId);
    } catch (error) {
      return rejectWithValue(extractApiError(error, 'Failed to load acquisition commercials.'));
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
