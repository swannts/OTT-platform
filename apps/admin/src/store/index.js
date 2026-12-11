import { configureStore } from '@reduxjs/toolkit';

import dashboardReducer from './slices/dashboardSlice';
import analyticsReducer from './slices/analyticsSlice';
import catalogReducer from './slices/catalogSlice';
import mediaReducer from './slices/mediaSlice';
import cmsReducer from './slices/cmsSlice';
import operationsReducer from './slices/operationsSlice';
import financeReducer from './slices/financeSlice';
import subscriptionsReducer from './slices/subscriptionsSlice';
import marketingReducer from './slices/marketingSlice';
import customersReducer from './slices/customersSlice';
import rbacReducer from './slices/rbacSlice';
import governanceReducer from './slices/governanceSlice';
import settingsReducer from './slices/settingsSlice';

export function makeStore() {
  return configureStore({
    reducer: {
      dashboard: dashboardReducer,
      analytics: analyticsReducer,
      catalog: catalogReducer,
      media: mediaReducer,
      cms: cmsReducer,
      operations: operationsReducer,
      finance: financeReducer,
      subscriptions: subscriptionsReducer,
      marketing: marketingReducer,
      customers: customersReducer,
      rbac: rbacReducer,
      governance: governanceReducer,
      settings: settingsReducer,
    },
    middleware: (getDefaultMiddleware) =>
      getDefaultMiddleware({
        serializableCheck: false,
      }),
  });
}

export * from './hooks';
