'use client';

import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import Alert from '@mui/material/Alert';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Chip from '@mui/material/Chip';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';
import Button from '@mui/material/Button';
import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { rbacApi } from 'src/features/rbac/api/rbac.api';

const typeLabels = { entertainment: 'Movie / series', video: 'Video', episode: 'Episode' };
const errorText = (error) => error?.response?.data?.message || 'The release calendar could not be loaded.';

export function ReleaseCalendarPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.CONTENT_VIEW);
  const [filters, setFilters] = useState({ from: '', to: '', content_type: '', publication: '' });
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(0);
  const [rowsPerPage, setRowsPerPage] = useState(25);
  const [rows, setRows] = useState([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const filterMethods = useForm({
    defaultValues: { from: '', to: '', content_type: '', publication: '', search: '' },
  });
  const fromVal = filterMethods.watch('from');
  const toVal = filterMethods.watch('to');
  const contentTypeVal = filterMethods.watch('content_type');
  const publicationVal = filterMethods.watch('publication');

  useEffect(() => {
    setPage(0);
    setFilters({ from: fromVal, to: toVal, content_type: contentTypeVal, publication: publicationVal });
  }, [fromVal, toVal, contentTypeVal, publicationVal]);

  const load = useCallback(async () => {
    if (!canView) return;
    setLoading(true); setError('');
    try {
      const result = await rbacApi.contentReleaseCalendar({
        from: filters.from || undefined,
        to: filters.to || undefined,
        content_type: filters.content_type || undefined,
        publication: filters.publication || undefined,
        search: search || undefined,
        page: page + 1,
        per_page: rowsPerPage,
      });
      setRows(result.data || []); setTotal(result.meta?.total || 0);
    } catch (cause) { setError(errorText(cause)); }
    finally { setLoading(false); }
  }, [canView, filters, page, rowsPerPage, search]);

  useEffect(() => { load(); }, [load]);

  const applySearch = filterMethods.handleSubmit((data) => {
    setPage(0);
    setSearch((data.search || '').trim());
  });
  const dateLabel = (value) => value ? new Date(`${value}T00:00:00Z`).toLocaleDateString(undefined, { timeZone: 'UTC' }) : '—';

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view catalog releases.</Alert></DashboardContent>;

  return <DashboardContent>
    <RbacPageHeader title="Content release calendar" description="Review catalog release dates across movies, series, episodes, and videos." />
    <Stack spacing={2}>
      {error && <Alert severity="error">{error}</Alert>}
      <Alert severity="info">This calendar reflects catalog release dates. An approved content review and existing media quality and licensing checks are still required before publication; entries here do not create or change a schedule.</Alert>
      <Card><CardContent>
        <Form methods={filterMethods} onSubmit={applySearch}>
          <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
            <Field.DatePicker name="from" size="small" label="From" fullWidth={false} valueFormat="YYYY-MM-DD" />
            <Field.DatePicker name="to" size="small" label="To" fullWidth={false} valueFormat="YYYY-MM-DD" />
            <Field.Select name="content_type" size="small" label="Catalog type" fullWidth={false} sx={{ minWidth: 175 }}><MenuItem value="">All types</MenuItem>{Object.entries(typeLabels).map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</Field.Select>
            <Field.Select name="publication" size="small" label="Publication" fullWidth={false} sx={{ minWidth: 150 }}><MenuItem value="">All states</MenuItem><MenuItem value="draft">Draft</MenuItem><MenuItem value="published">Published</MenuItem></Field.Select>
            <Field.Text name="search" size="small" label="Search title" fullWidth={false} sx={{ minWidth: 200 }} />
            <Button type="submit" variant="contained">Search</Button>
          </Stack>
        </Form>
        <Table size="small" sx={{ minWidth: 800 }}><TableHead><TableRow>{['Release date', 'Content', 'Type', 'Publication', 'Artwork'].map((label) => <TableCell key={label}>{label}</TableCell>)}</TableRow></TableHead><TableBody>
          {rows.map((row) => <TableRow key={`${row.content_type}:${row.content_id}`} hover>
            <TableCell>{dateLabel(row.release_date)}</TableCell>
            <TableCell><Typography variant="subtitle2">{row.title || `Catalog item ${row.content_id}`}</Typography>{row.series_title && <Typography variant="caption" color="text.secondary">{row.series_title}</Typography>}<Typography display="block" variant="caption" color="text.secondary">{row.content_id}</Typography></TableCell>
            <TableCell>{typeLabels[row.content_type]}{row.subtype ? ` · ${row.subtype}` : ''}</TableCell>
            <TableCell><Chip size="small" label={row.publication_status} color={row.publication_status === 'published' ? 'success' : 'default'} /></TableCell>
            <TableCell>{row.artwork_url ? <a href={row.artwork_url} target="_blank" rel="noreferrer">Preview artwork</a> : '—'}</TableCell>
          </TableRow>)}
          {!loading && rows.length === 0 && <TableRow><TableCell colSpan={5} align="center">No catalog releases match these filters.</TableCell></TableRow>}
          {loading && <TableRow><TableCell colSpan={5} align="center">Loading release calendar…</TableCell></TableRow>}
        </TableBody></Table>
        <TablePagination component="div" count={total} page={page} onPageChange={(_, value) => setPage(value)} rowsPerPage={rowsPerPage} onRowsPerPageChange={(event) => { setRowsPerPage(Number(event.target.value)); setPage(0); }} rowsPerPageOptions={[10, 25, 50]} />
      </CardContent></Card>
    </Stack>
  </DashboardContent>;
}
