'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';

import Alert from '@mui/material/Alert';
import Avatar from '@mui/material/Avatar';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Divider from '@mui/material/Divider';
import IconButton from '@mui/material/IconButton';
import Skeleton from '@mui/material/Skeleton';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Tooltip from '@mui/material/Tooltip';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { Iconify } from 'src/components/iconify';
import { Scrollbar } from 'src/components/scrollbar';
import { DashboardContent } from 'src/layouts/dashboard';

import { useAuthContext } from 'src/auth/hooks';

import { PERMISSIONS, hasPermission } from '../permissions';
import { rbacApi } from '../api/rbac.api';
import { RbacPageHeader } from './RbacPageHeader';

// ----------------------------------------------------------------------

const EMPTY_FILTERS = {
  actor_id: '',
  action: '',
  resource_id: '',
  from: '',
  to: '',
};

function formatUtcParts(iso) {
  if (!iso) return { date: '—', time: '' };
  const parsed = new Date(iso);
  if (Number.isNaN(parsed.getTime())) return { date: String(iso), time: '' };

  const date = parsed.toLocaleDateString('en-US', {
    timeZone: 'UTC',
    month: 'short',
    day: 'numeric',
    year: 'numeric',
  });
  const time = `${parsed.toLocaleTimeString('en-GB', {
    timeZone: 'UTC',
    hour12: false,
  })} UTC`;

  return { date, time };
}

function shortId(id) {
  if (!id) return '';
  const value = String(id);
  if (value.length <= 18) return value;
  return `${value.slice(0, 8)}…${value.slice(-7)}`;
}

function initialsOf(name) {
  const parts = String(name || 'S').trim().split(/\s+/).filter(Boolean);
  if (parts.length >= 2) return `${parts[0][0]}${parts[1][0]}`.toUpperCase();
  return String(parts[0] || 'S').slice(0, 2).toUpperCase();
}

function summarizeChange(after, before) {
  const payload =
    after && typeof after === 'object' && Object.keys(after).length > 0
      ? after
      : before && typeof before === 'object' && Object.keys(before).length > 0
        ? before
        : null;

  if (!payload) return 'No payload';

  const entries = Object.entries(payload);
  const preview = entries
    .slice(0, 2)
    .map(([key, value]) => {
      const text =
        value === null || value === undefined
          ? 'null'
          : typeof value === 'object'
            ? JSON.stringify(value)
            : String(value);
      return `${key}: ${text}`;
    })
    .join(' · ');

  return entries.length > 2 ? `${preview} (+${entries.length - 2} more)` : preview;
}

// ----------------------------------------------------------------------

export function AuditLogPage() {
  const { user } = useAuthContext();
  const [rows, setRows] = useState([]);
  const [filters, setFilters] = useState(EMPTY_FILTERS);
  const [page, setPage] = useState(0);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [selectedRow, setSelectedRow] = useState(null);
  const [copied, setCopied] = useState(false);

  const filterMethods = useForm({
    defaultValues: EMPTY_FILTERS,
  });

  const activeFilters = useMemo(
    () => Object.fromEntries(Object.entries(filters).filter(([, value]) => value.trim() !== '')),
    [filters]
  );

  const hasActiveFilters = Object.keys(activeFilters).length > 0;

  const load = useCallback(async () => {
    return rbacApi.listAuditLogs({ ...activeFilters, page: page + 1, per_page: 25 });
  }, [activeFilters, page]);

  useEffect(() => {
    let active = true;
    load()
      .then((response) => {
        if (!active) return;
        setRows(response.data || []);
        setTotal(response.meta?.total || 0);
        setError('');
      })
      .catch((loadError) => {
        if (active) setError(loadError.message || 'Audit records could not be loaded.');
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [load]);

  const updateFilter = (name, value) => {
    setLoading(true);
    setError('');
    filterMethods.setValue(name, value);
    setFilters((current) => ({ ...current, [name]: value }));
    setPage(0);
  };

  const resetFilters = () => {
    setLoading(true);
    setError('');
    filterMethods.reset(EMPTY_FILTERS);
    setFilters(EMPTY_FILTERS);
    setPage(0);
  };

  const handleCopyPayload = async () => {
    if (!selectedRow) return;
    const text = JSON.stringify(
      {
        before: selectedRow.before ?? null,
        after: selectedRow.after ?? null,
      },
      null,
      2
    );
    try {
      await navigator.clipboard.writeText(text);
      setCopied(true);
      setTimeout(() => setCopied(false), 1800);
    } catch {
      setCopied(false);
    }
  };

  const exportUrl = rbacApi.auditExportUrl(activeFilters);

  const selectedUtc = selectedRow ? formatUtcParts(selectedRow.created_at) : null;

  return (
    <DashboardContent>
      <RbacPageHeader
        title="Administrative audit log"
        description="Review recorded role, permission, invitation, account and session changes. Audit records are read-only."
        action={
          hasPermission(user, PERMISSIONS.AUDIT_EXPORT) ? (
            <Button
              component="a"
              href={exportUrl}
              variant="outlined"
              startIcon={<Iconify icon="solar:download-outline" />}
            >
              Export CSV
            </Button>
          ) : null
        }
      />

      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}

        <Card>
          <Form methods={filterMethods} onSubmit={(event) => event.preventDefault()}>
            <Stack
              direction={{ xs: 'column', md: 'row' }}
              spacing={1.5}
              alignItems={{ xs: 'stretch', md: 'center' }}
              flexWrap="wrap"
              useFlexGap
              sx={{ p: 2 }}
            >
              <Field.Text
                name="actor_id"
                size="small"
                type="number"
                label="Actor ID"
                fullWidth={false}
                sx={{ width: { xs: '100%', sm: 130 } }}
                onChange={(event) => updateFilter('actor_id', event.target.value)}
              />
              <Field.Text
                name="action"
                size="small"
                label="Action"
                fullWidth={false}
                sx={{ width: { xs: '100%', sm: 210 } }}
                onChange={(event) => updateFilter('action', event.target.value)}
              />
              <Field.Text
                name="resource_id"
                size="small"
                label="Resource ID"
                fullWidth={false}
                sx={{ width: { xs: '100%', sm: 220 } }}
                onChange={(event) => updateFilter('resource_id', event.target.value)}
              />
              <Field.DatePicker
                name="from"
                size="small"
                label="From"
                fullWidth={false}
                valueFormat="YYYY-MM-DD"
                slotProps={{ textField: { sx: { width: { xs: '100%', sm: 170 } } } }}
                onValueChange={(value) => updateFilter('from', value)}
              />
              <Field.DatePicker
                name="to"
                size="small"
                label="To"
                fullWidth={false}
                valueFormat="YYYY-MM-DD"
                slotProps={{ textField: { sx: { width: { xs: '100%', sm: 170 } } } }}
                onValueChange={(value) => updateFilter('to', value)}
              />
              {hasActiveFilters && (
                <Button
                  size="small"
                  color="inherit"
                  variant="soft"
                  startIcon={<Iconify icon="eva:close-fill" width={16} />}
                  onClick={resetFilters}
                  sx={{ height: 40, px: 1.5 }}
                >
                  Clear
                </Button>
              )}
            </Stack>
          </Form>

          <Divider />

          <Scrollbar>
            <TableContainer sx={{ minWidth: 880 }}>
              <Table size="small">
                <TableHead>
                  <TableRow>
                    <TableCell sx={{ width: 155, whiteSpace: 'nowrap' }}>Time (UTC)</TableCell>
                    <TableCell sx={{ width: 200 }}>Actor</TableCell>
                    <TableCell sx={{ width: 210 }}>Action</TableCell>
                    <TableCell sx={{ width: 210 }}>Resource</TableCell>
                    <TableCell sx={{ width: 110 }}>Outcome</TableCell>
                    <TableCell>Change</TableCell>
                    <TableCell align="right" sx={{ width: 108 }}>
                      Details
                    </TableCell>
                  </TableRow>
                </TableHead>
                <TableBody>
                  {loading &&
                    Array.from({ length: 6 }).map((_, index) => (
                      <TableRow key={`skeleton-${index}`}>
                        <TableCell><Skeleton variant="text" width={110} /></TableCell>
                        <TableCell><Skeleton variant="text" width={140} /></TableCell>
                        <TableCell><Skeleton variant="rounded" width={150} height={24} /></TableCell>
                        <TableCell><Skeleton variant="text" width={140} /></TableCell>
                        <TableCell><Skeleton variant="rounded" width={72} height={24} /></TableCell>
                        <TableCell><Skeleton variant="text" width={220} /></TableCell>
                        <TableCell align="right"><Skeleton variant="rounded" width={68} height={28} sx={{ ml: 'auto' }} /></TableCell>
                      </TableRow>
                    ))}

                  {!loading &&
                    rows.map((row) => {
                      const utc = formatUtcParts(row.created_at);
                      const actorName = row.actor?.name || (row.actor_id ? `User #${row.actor_id}` : 'System');
                      const actorSub = row.actor?.email || (row.actor_id ? `Actor #${row.actor_id}` : 'Automated');
                      const resourceType = row.resource_type?.split('\\').pop() || '—';
                      const resourceId = row.resource_id ? String(row.resource_id) : '';
                      const isSuccess = row.outcome === 'success';
                      const changePreview = summarizeChange(row.after, row.before);

                      return (
                        <TableRow key={row.id} hover>
                          <TableCell sx={{ whiteSpace: 'nowrap' }}>
                            <Typography variant="subtitle2" noWrap>
                              {utc.date}
                            </Typography>
                            {utc.time && (
                              <Typography
                                variant="caption"
                                color="text.secondary"
                                sx={{ fontVariantNumeric: 'tabular-nums' }}
                              >
                                {utc.time}
                              </Typography>
                            )}
                          </TableCell>

                          <TableCell>
                            <Stack direction="row" spacing={1.25} alignItems="center">
                              <Avatar
                                sx={{
                                  width: 30,
                                  height: 30,
                                  fontSize: 12,
                                  fontWeight: 600,
                                  bgcolor: 'primary.lighter',
                                  color: 'primary.darker',
                                }}
                              >
                                {initialsOf(actorName)}
                              </Avatar>
                              <Box sx={{ minWidth: 0 }}>
                                <Typography variant="subtitle2" noWrap>
                                  {actorName}
                                </Typography>
                                <Typography variant="caption" color="text.secondary" noWrap display="block">
                                  {actorSub}
                                </Typography>
                              </Box>
                            </Stack>
                          </TableCell>

                          <TableCell>
                            <Chip
                              size="small"
                              variant="outlined"
                              label={row.action || '—'}
                              sx={{
                                fontFamily: 'monospace',
                                fontSize: '0.75rem',
                                maxWidth: 230,
                              }}
                            />
                          </TableCell>

                          <TableCell>
                            <Typography variant="subtitle2" noWrap>
                              {resourceType}
                            </Typography>
                            {resourceId ? (
                              <Tooltip title={resourceId} arrow>
                                <Typography
                                  variant="caption"
                                  color="text.secondary"
                                  sx={{ fontFamily: 'monospace', display: 'block' }}
                                  noWrap
                                >
                                  #{shortId(resourceId)}
                                </Typography>
                              </Tooltip>
                            ) : (
                              <Typography variant="caption" color="text.disabled">
                                —
                              </Typography>
                            )}
                          </TableCell>

                          <TableCell>
                            <Chip
                              size="small"
                              variant="soft"
                              color={isSuccess ? 'success' : 'error'}
                              label={isSuccess ? 'Success' : row.outcome || 'Failed'}
                              sx={{ textTransform: 'capitalize', fontWeight: 600 }}
                            />
                          </TableCell>

                          <TableCell sx={{ maxWidth: 320 }}>
                            <Typography variant="body2" color="text.secondary" noWrap>
                              {changePreview}
                            </Typography>
                          </TableCell>

                          <TableCell align="right">
                            <Button
                              size="small"
                              variant="outlined"
                              color="inherit"
                              startIcon={<Iconify icon="solar:eye-bold" width={16} />}
                              onClick={() => {
                                setCopied(false);
                                setSelectedRow(row);
                              }}
                              sx={{ whiteSpace: 'nowrap' }}
                            >
                              View
                            </Button>
                          </TableCell>
                        </TableRow>
                      );
                    })}

                  {!loading && rows.length === 0 && (
                    <TableRow>
                      <TableCell colSpan={7} align="center" sx={{ py: 6 }}>
                        <Typography variant="subtitle2" gutterBottom>
                          No audit records found
                        </Typography>
                        <Typography variant="body2" color="text.secondary">
                          Try adjusting or clearing the active filters.
                        </Typography>
                      </TableCell>
                    </TableRow>
                  )}
                </TableBody>
              </Table>
            </TableContainer>
          </Scrollbar>

          <Divider />

          <TablePagination
            component="div"
            count={total}
            page={page}
            onPageChange={(_, nextPage) => {
              setLoading(true);
              setError('');
              setPage(nextPage);
            }}
            rowsPerPage={25}
            rowsPerPageOptions={[25]}
          />
        </Card>
      </Stack>

      <Dialog
        open={Boolean(selectedRow)}
        onClose={() => setSelectedRow(null)}
        fullWidth
        maxWidth="md"
      >
        <DialogTitle sx={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', pr: 2 }}>
          <Stack direction="row" spacing={1.25} alignItems="center">
            <Typography variant="h6">Audit record details</Typography>
            {selectedRow && (
              <Chip
                size="small"
                variant="soft"
                color={selectedRow.outcome === 'success' ? 'success' : 'error'}
                label={selectedRow.outcome === 'success' ? 'Success' : selectedRow.outcome || 'Failed'}
                sx={{ textTransform: 'capitalize' }}
              />
            )}
          </Stack>
          <IconButton aria-label="Close" size="small" onClick={() => setSelectedRow(null)}>
            <Iconify icon="eva:close-fill" />
          </IconButton>
        </DialogTitle>

        <DialogContent dividers>
          {selectedRow && (
            <Stack spacing={2.5}>
              <Box
                sx={{
                  display: 'grid',
                  gap: 2,
                  gridTemplateColumns: { xs: '1fr', sm: 'repeat(2, 1fr)' },
                  p: 2,
                  borderRadius: 1.5,
                  bgcolor: 'background.neutral',
                }}
              >
                <Box>
                  <Typography variant="caption" color="text.secondary" display="block">
                    Timestamp (UTC)
                  </Typography>
                  <Typography variant="subtitle2">
                    {selectedUtc ? `${selectedUtc.date} · ${selectedUtc.time}` : '—'}
                  </Typography>
                </Box>
                <Box>
                  <Typography variant="caption" color="text.secondary" display="block">
                    Actor
                  </Typography>
                  <Typography variant="subtitle2">
                    {selectedRow.actor?.name || (selectedRow.actor_id ? `User #${selectedRow.actor_id}` : 'System')}
                    {selectedRow.actor?.email ? ` (${selectedRow.actor.email})` : ''}
                  </Typography>
                </Box>
                <Box>
                  <Typography variant="caption" color="text.secondary" display="block">
                    Action
                  </Typography>
                  <Typography variant="body2" sx={{ fontFamily: 'monospace' }}>
                    {selectedRow.action || '—'}
                  </Typography>
                </Box>
                <Box>
                  <Typography variant="caption" color="text.secondary" display="block">
                    Resource
                  </Typography>
                  <Typography variant="body2" sx={{ fontFamily: 'monospace', wordBreak: 'break-all' }}>
                    {selectedRow.resource_type?.split('\\').pop() || '—'}
                    {selectedRow.resource_id ? ` #${selectedRow.resource_id}` : ''}
                  </Typography>
                </Box>
              </Box>

              {selectedRow.before && Object.keys(selectedRow.before).length > 0 && (
                <Box>
                  <Typography variant="subtitle2" sx={{ mb: 1 }}>
                    Before
                  </Typography>
                  <Box
                    component="pre"
                    sx={{
                      m: 0,
                      p: 2,
                      borderRadius: 1.5,
                      bgcolor: 'background.neutral',
                      fontSize: '0.75rem',
                      fontFamily: 'monospace',
                      overflow: 'auto',
                      maxHeight: 240,
                    }}
                  >
                    {JSON.stringify(selectedRow.before, null, 2)}
                  </Box>
                </Box>
              )}

              <Box>
                <Stack direction="row" alignItems="center" justifyContent="space-between" sx={{ mb: 1 }}>
                  <Typography variant="subtitle2">After</Typography>
                  <Button
                    size="small"
                    variant="text"
                    startIcon={<Iconify icon="solar:copy-bold" width={16} />}
                    onClick={handleCopyPayload}
                  >
                    {copied ? 'Copied' : 'Copy JSON'}
                  </Button>
                </Stack>
                <Box
                  component="pre"
                  sx={{
                    m: 0,
                    p: 2,
                    borderRadius: 1.5,
                    bgcolor: 'background.neutral',
                    fontSize: '0.75rem',
                    fontFamily: 'monospace',
                    overflow: 'auto',
                    maxHeight: 320,
                  }}
                >
                  {JSON.stringify(selectedRow.after || {}, null, 2)}
                </Box>
              </Box>
            </Stack>
          )}
        </DialogContent>

        <DialogActions>
          <Button onClick={() => setSelectedRow(null)}>Close</Button>
        </DialogActions>
      </Dialog>
    </DashboardContent>
  );
}
