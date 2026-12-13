'use client';

import { useEffect, useMemo, useState } from 'react';
import Alert from '@mui/material/Alert';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Grid from '@mui/material/Grid';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';

import { CardGridSkeleton } from 'src/components/skeletons';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { fetchTechnicalOpsOverview } from 'src/store/slices/operationsSlice';
import {
  fetchAnalyticsOverview,
  fetchFinanceOverview,
  fetchMarketingOverview,
  fetchMediaOverview,
  fetchSubscriptionsOverview,
} from 'src/store/slices/rbacSlice';
import { hasPermission } from '../permissions';
import { RbacPageHeader } from './RbacPageHeader';

const domainSections = [
  { permission: 'media.view', title: 'Media', thunk: fetchMediaOverview },
  { permission: 'subscriptions.view', title: 'Subscriptions', thunk: fetchSubscriptionsOverview },
  { permission: 'finance.payments.view', title: 'Finance', thunk: fetchFinanceOverview },
  { permission: 'marketing.campaigns.manage', title: 'Marketing', thunk: fetchMarketingOverview },
  { permission: 'analytics.audience.view', title: 'Analytics', thunk: fetchAnalyticsOverview },
];

export function OperationsOverviewPage() {
  const { user } = useAuthContext();
  const dispatch = useAppDispatch();
  const technicalOpsState = useAppSelector((state) => state.operations.technicalOpsOverview);
  const canViewTechnicalOps = hasPermission(user, 'operations.health.view');
  const [domainResults, setDomainResults] = useState([]);
  const [domainLoading, setDomainLoading] = useState(true);

  useEffect(() => {
    let active = true;
    if (canViewTechnicalOps) {
      dispatch(fetchTechnicalOpsOverview());
    }
    const available = domainSections.filter((section) => hasPermission(user, section.permission));
    Promise.all(available.map(async (section) => {
      try {
        const response = await dispatch(section.thunk()).unwrap();
        return { ...section, data: response.data, error: '' };
      } catch (error) {
        return { ...section, data: null, error: typeof error === 'string' ? error : error?.message || 'This summary could not be loaded.' };
      }
    })).then((items) => {
      if (active) { setDomainResults(items); setDomainLoading(false); }
    });
    return () => { active = false; };
  }, [canViewTechnicalOps, dispatch, user]);

  const results = useMemo(() => {
    if (!canViewTechnicalOps) return domainResults;
    return [
      ...domainResults,
      {
        permission: 'operations.health.view',
        title: 'Technical operations',
        data: technicalOpsState.data?.data ?? null,
        error: technicalOpsState.error || '',
      },
    ];
  }, [canViewTechnicalOps, domainResults, technicalOpsState.data, technicalOpsState.error]);

  const loading = domainLoading || (canViewTechnicalOps && technicalOpsState.loading);

  return (
    <DashboardContent>
      <RbacPageHeader title="Operations & reports" description="Domain summaries are loaded from permission-protected Laravel endpoints. Sensitive payment, customer, and integration data are not included." />
      {loading ? <CardGridSkeleton count={6} md={4} height={180} /> : (
        <Grid container spacing={2}>
          {results.map((section) => (
            <Grid item key={section.title} xs={12} sm={6} lg={4}>
              <Card sx={{ height: 1 }}>
                <CardContent>
                  <Typography variant="h6" sx={{ mb: 2 }}>{section.title}</Typography>
                  {section.error ? <Alert severity="error">{section.error}</Alert> : (
                    <Stack spacing={1}>
                      {Object.entries(section.data || {}).map(([label, value]) => (
                        <Stack key={label} direction="row" justifyContent="space-between" spacing={2}>
                          <Typography variant="body2" color="text.secondary">{label.replaceAll('_', ' ')}</Typography>
                          <Typography variant="subtitle2">{value === null ? 'Not configured' : String(value)}</Typography>
                        </Stack>
                      ))}
                    </Stack>
                  )}
                </CardContent>
              </Card>
            </Grid>
          ))}
        </Grid>
      )}
    </DashboardContent>
  );
}
