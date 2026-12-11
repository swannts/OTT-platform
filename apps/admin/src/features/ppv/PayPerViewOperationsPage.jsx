'use client';

import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';
import Link from 'next/link';
import { Form, Field } from 'src/components/hook-form';
import { TableSkeletonRows } from 'src/components/skeletons';
import { StatusChip } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { fetchPpvOffers, selectSubscriptions } from 'src/store/slices/subscriptionsSlice';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';

const typeOptions = [['', 'All content types'], ['movie', 'Movies / series'], ['episode', 'Episodes'], ['video', 'Videos']];

export function PayPerViewOperationsPage() {
  const dispatch = useAppDispatch();
  const { data: offersPayload, loading, error } = useAppSelector((state) => selectSubscriptions(state).ppvOffers);
  const rows = offersPayload?.data || [];
  const total = offersPayload?.meta?.total || 0;
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.PPV_OPERATIONS_VIEW);
  const [search, setSearch] = useState('');
  const [contentType, setContentType] = useState('');
  const [status, setStatus] = useState('');
  const [page, setPage] = useState(0);

  const filterMethods = useForm({ defaultValues: { search: '', content_type: '', status: '' } });

  const load = useCallback(() => {
    if (!canView) return Promise.resolve();
    return dispatch(fetchPpvOffers({ search: search || undefined, content_type: contentType || undefined, status: status || undefined, page: page + 1, per_page: 25 }));
  }, [canView, contentType, dispatch, page, search, status]);
  useEffect(() => { void load(); }, [load]);

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view PPV operations.</Alert></DashboardContent>;

  return (
    <DashboardContent>
      <Stack spacing={3}>
        <Stack direction={{ xs: 'column', md: 'row' }} alignItems={{ md: 'center' }} justifyContent="space-between" spacing={2}>
          <div><Typography variant="h4">Pay-per-view operations</Typography><Typography color="text.secondary">Review catalog rental terms and current access. Payment collection and refunds stay in finance operations.</Typography></div>
          <Button component={Link} href="/dashboard/catalog" variant="contained">Manage offers in catalog</Button>
        </Stack>
        <SectionAnalyticsSummary domain="ppv" />
        {error && <Alert severity="error">{error}</Alert>}
        <Alert severity="info">The existing fulfillment path derives rental expiry from the availability-window field. Confirm the intended commercial meaning before changing offer terms; the separately configured rental duration is not currently authoritative for that expiry.</Alert>
        <Card sx={{ p: 2 }}>
          <Form methods={filterMethods} onSubmit={(event) => event.preventDefault()}>
            <Stack direction={{ xs: 'column', md: 'row' }} spacing={2}>
              <Field.Text name="search" size="small" label="Search titles" fullWidth={false} onChange={(event) => { filterMethods.setValue('search', event.target.value); setSearch(event.target.value); setPage(0); }} />
              <Field.Select name="content_type" size="small" label="Content type" fullWidth={false} onChange={(event) => { filterMethods.setValue('content_type', event.target.value); setContentType(event.target.value); setPage(0); }} sx={{ minWidth: 190 }}>{typeOptions.map(([value, label]) => <MenuItem key={value || 'all'} value={value}>{label}</MenuItem>)}</Field.Select>
              <Field.Select name="status" size="small" label="Offer status" fullWidth={false} onChange={(event) => { filterMethods.setValue('status', event.target.value); setStatus(event.target.value); setPage(0); }} sx={{ minWidth: 170 }}><MenuItem value="">All statuses</MenuItem><MenuItem value="active">Active</MenuItem><MenuItem value="inactive">Inactive</MenuItem></Field.Select>
            </Stack>
          </Form>
        </Card>
        <Card><TableContainer><Table size="small"><TableHead><TableRow><TableCell>Title</TableCell><TableCell>Type</TableCell><TableCell>Price</TableCell><TableCell>Purchase terms</TableCell><TableCell>Access</TableCell><TableCell>Status</TableCell><TableCell>Updated</TableCell></TableRow></TableHead><TableBody>{loading ? <TableSkeletonRows columns={7} rows={5} hasAction={false} statusCol={5} /> : rows.length === 0 ? <TableRow><TableCell colSpan={7}>No PPV offers match these filters.</TableCell></TableRow> : rows.map((row) => <TableRow key={`${row.content_type}:${row.id}`}><TableCell><Typography variant="body2" fontWeight={600}>{row.title || 'Untitled'}</Typography>{row.title_bn && <Typography variant="caption" display="block" color="text.secondary">{row.title_bn}</Typography>}{row.series_title && <Typography variant="caption" display="block" color="text.secondary">{row.series_title}</Typography>}</TableCell><TableCell>{row.content_type}</TableCell><TableCell>{row.price == null ? 'Not set' : `৳${Number(row.price).toLocaleString('en-BD', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`}{row.discount && Number(row.discount) > 0 ? <Typography variant="caption" display="block" color="text.secondary">{row.discount}% discount</Typography> : null}</TableCell><TableCell>{row.purchase_type || 'Not set'}<Typography variant="caption" display="block" color="text.secondary">Access duration: {row.access_duration ?? '—'} day(s)</Typography><Typography variant="caption" display="block" color="text.secondary">Availability window: {row.available_for ?? '—'} day(s)</Typography></TableCell><TableCell><Typography variant="body2">{row.active_access} active</Typography><Typography variant="caption" color="text.secondary">{row.total_access} total records</Typography></TableCell><TableCell><StatusChip status={row.status ? 'active' : 'inactive'} /></TableCell><TableCell>{row.updated_at ? new Date(row.updated_at).toLocaleDateString() : '—'}</TableCell></TableRow>)}</TableBody></Table></TableContainer><TablePagination component="div" count={total} page={page} onPageChange={(_, nextPage) => setPage(nextPage)} rowsPerPage={25} rowsPerPageOptions={[25]} /></Card>
        <Typography variant="caption" color="text.secondary">Rental counts are entitlement records in the PPV ledger, not a revenue calculation. Use Finance operations for verified collections, refunds, and provider reconciliation.</Typography>
      </Stack>
    </DashboardContent>
  );
}
