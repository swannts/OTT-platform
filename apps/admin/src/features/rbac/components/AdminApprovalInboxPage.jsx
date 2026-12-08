'use client';

import { useCallback, useEffect, useState } from 'react';
import Link from 'next/link';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import MenuItem from '@mui/material/MenuItem';
import Select from '@mui/material/Select';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasAnyPermission, hasPermission } from '../permissions';
import { rbacApi } from '../api/rbac.api';
import { AccessDeniedView } from './AccessDeniedView';
import { RbacPageHeader } from './RbacPageHeader';

const APPROVAL_PERMISSIONS = [
  'content.approve', 'licensing.acquisition.approve', 'media.quality.review', 'marketing.campaigns.approve',
  'finance.refunds.approve', 'finance.expenses.approve', 'finance.budgets.approve',
  'partners.directory.approve', 'cms.faqs.approve', 'cms.blogs.approve', 'advertising.campaigns.approve', 'privacy.requests.approve',
];
const DOMAIN_NAMES = {
  content: 'Content review', acquisition: 'Acquisition', media: 'Media replacement', media_quality: 'Media quality',
  campaigns: 'Campaigns', refunds: 'Refunds', expenses: 'Expense claims', budgets: 'Budgets', partners: 'Partner onboarding', faqs: 'FAQ publication', blogs: 'Blog publication', advertising: 'Advertising campaigns', privacy: 'Privacy requests',
};
const DOMAIN_PERMISSIONS = {
  content: 'content.approve', acquisition: 'licensing.acquisition.approve', media: 'media.quality.review', media_quality: 'media.quality.review',
  campaigns: 'marketing.campaigns.approve', refunds: 'finance.refunds.approve',
  expenses: 'finance.expenses.approve', budgets: 'finance.budgets.approve', partners: 'partners.directory.approve',
  faqs: 'cms.faqs.approve', blogs: 'cms.blogs.approve', advertising: 'advertising.campaigns.approve', privacy: 'privacy.requests.approve',
};

export function AdminApprovalInboxPage() {
  const { user } = useAuthContext();
  const [domain, setDomain] = useState('all');
  const [page, setPage] = useState(1);
  const [result, setResult] = useState({ data: [], meta: { total: 0, last_page: 1, counts_by_domain: {} } });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      setResult(await rbacApi.approvalInbox({ ...(domain !== 'all' ? { domain } : {}), page, per_page: 25 }));
    } catch (cause) {
      setError(cause.response?.data?.message || 'The approval queue could not be loaded.');
    } finally {
      setLoading(false);
    }
  }, [domain, page]);

  useEffect(() => { load(); }, [load]);

  if (!hasAnyPermission(user, APPROVAL_PERMISSIONS)) return <AccessDeniedView />;

  const { data, meta } = result;
  return (
    <DashboardContent>
      <RbacPageHeader title="Approval inbox" description="Review pending decisions from content, licensing, finance, media and marketing. Final decisions stay in each domain’s controlled workflow." />
      <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap" sx={{ mb: 2 }}>
        <Chip label={`${meta.total} pending`} color={meta.total ? 'warning' : 'default'} />
        {Object.entries(meta.counts_by_domain || {}).filter(([, count]) => count > 0).map(([key, count]) => (
          <Chip key={key} label={`${DOMAIN_NAMES[key] || key}: ${count}`} variant="outlined" />
        ))}
      </Stack>
      <Card>
        <Stack direction={{ xs: 'column', sm: 'row' }} alignItems={{ sm: 'center' }} justifyContent="space-between" spacing={2} sx={{ p: 2 }}>
          <Box>
            <Typography variant="h6">Pending approvals</Typography>
            <Typography variant="body2" color="text.secondary">This inbox aggregates authorized queues; approval rules and audit records remain owned by each department.</Typography>
          </Box>
          <Stack direction="row" spacing={1}>
            <Select size="small" value={domain} onChange={(event) => { setDomain(event.target.value); setPage(1); }} aria-label="Filter approval domain" sx={{ minWidth: 190 }}>
              <MenuItem value="all">All available domains</MenuItem>
              {Object.entries(DOMAIN_NAMES).filter(([key]) => hasPermission(user, DOMAIN_PERMISSIONS[key])).map(([key, name]) => <MenuItem key={key} value={key}>{name}</MenuItem>)}
            </Select>
            <Button onClick={load} disabled={loading}>Refresh</Button>
          </Stack>
        </Stack>
        {error && <Alert severity="error" sx={{ mx: 2, mb: 2 }}>{error}</Alert>}
        <TableContainer>
          <Table>
            <TableHead><TableRow><TableCell>Request</TableCell><TableCell>Department</TableCell><TableCell>Submitted</TableCell><TableCell>Status</TableCell><TableCell align="right">Action</TableCell></TableRow></TableHead>
            <TableBody>
              {data.map((item) => (
                <TableRow key={item.id} hover>
                  <TableCell><Typography variant="subtitle2">{item.title}</Typography><Typography variant="caption" color="text.secondary">{item.summary || item.type}</Typography></TableCell>
                  <TableCell>{DOMAIN_NAMES[item.domain] || item.domain}</TableCell>
                  <TableCell>{item.submitted_at ? new Date(`${item.submitted_at.replace(' ', 'T')}Z`).toLocaleString() : '—'}</TableCell>
                  <TableCell><Chip size="small" label={item.status.replaceAll('_', ' ')} /></TableCell>
                  <TableCell align="right"><Button size="small" component={Link} href={item.href}>Open workflow</Button></TableCell>
                </TableRow>
              ))}
              {!loading && data.length === 0 && <TableRow><TableCell colSpan={5} align="center"><Typography color="text.secondary" sx={{ py: 4 }}>{error ? 'Queue unavailable.' : 'No pending approvals in the selected scope.'}</Typography></TableCell></TableRow>}
              {loading && <TableRow><TableCell colSpan={5} align="center"><Typography color="text.secondary" sx={{ py: 4 }}>Loading approvals…</Typography></TableCell></TableRow>}
            </TableBody>
          </Table>
        </TableContainer>
        <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ p: 2 }}>
          <Typography variant="body2" color="text.secondary">Page {page} of {Math.min(meta.last_page || 1, 20)} · {meta.total || 0} pending</Typography>
          <Stack direction="row" spacing={1}>
            <Button disabled={loading || page <= 1} onClick={() => setPage((value) => value - 1)}>Previous</Button>
            <Button disabled={loading || page >= Math.min(meta.last_page || 1, 20)} onClick={() => setPage((value) => value + 1)}>Next</Button>
          </Stack>
        </Stack>
      </Card>
    </DashboardContent>
  );
}
