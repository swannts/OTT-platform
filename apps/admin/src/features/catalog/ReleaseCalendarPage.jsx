'use client';

import { useCallback, useEffect, useState } from 'react';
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
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';
import Button from '@mui/material/Button';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { RbacPageHeader } from 'src/features/rbac/components/RbacPageHeader';
import { rbacApi } from 'src/features/rbac/api/rbac.api';

const typeLabels = { entertainment: 'Movie / series', video: 'Video', episode: 'Episode' };
const errorText = (error) => error?.response?.data?.message || 'The release calendar could not be loaded.';

export function ReleaseCalendarPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'content.view');
  const [filters, setFilters] = useState({ from: '', to: '', content_type: '', publication: '' });
  const [searchInput, setSearchInput] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(0);
  const [rowsPerPage, setRowsPerPage] = useState(25);
  const [rows, setRows] = useState([]);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');

  const load = useCallback(async () => {
    if (!canView) return;
    setLoading(true); setError('');
    try {
      const result = await rbacApi.contentReleaseCalendar({ ...filters, search: search || undefined, page: page + 1, per_page: rowsPerPage });
      setRows(result.data || []); setTotal(result.meta?.total || 0);
    } catch (cause) { setError(errorText(cause)); }
    finally { setLoading(false); }
  }, [canView, filters, page, rowsPerPage, search]);

  useEffect(() => { load(); }, [load]);

  const updateFilter = (field) => (event) => { setPage(0); setFilters((current) => ({ ...current, [field]: event.target.value })); };
  const applySearch = (event) => { event.preventDefault(); setPage(0); setSearch(searchInput.trim()); };
  const dateLabel = (value) => value ? new Date(`${value}T00:00:00Z`).toLocaleDateString(undefined, { timeZone: 'UTC' }) : '—';

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view catalog releases.</Alert></DashboardContent>;

  return <DashboardContent>
    <RbacPageHeader title="Content release calendar" description="Review catalog release dates across movies, series, episodes, and videos." />
    <Stack spacing={2}>
      {error && <Alert severity="error">{error}</Alert>}
      <Alert severity="info">This calendar reflects catalog release dates. An approved content review and existing media quality and licensing checks are still required before publication; entries here do not create or change a schedule.</Alert>
      <Card><CardContent>
        <Stack component="form" onSubmit={applySearch} direction={{ xs: 'column', md: 'row' }} spacing={1.5} sx={{ mb: 2 }}>
          <TextField size="small" label="From" type="date" value={filters.from} onChange={updateFilter('from')} InputLabelProps={{ shrink: true }} />
          <TextField size="small" label="To" type="date" value={filters.to} onChange={updateFilter('to')} InputLabelProps={{ shrink: true }} />
          <TextField size="small" select label="Catalog type" value={filters.content_type} onChange={updateFilter('content_type')} sx={{ minWidth: 175 }}><MenuItem value="">All types</MenuItem>{Object.entries(typeLabels).map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}</TextField>
          <TextField size="small" select label="Publication" value={filters.publication} onChange={updateFilter('publication')} sx={{ minWidth: 150 }}><MenuItem value="">All states</MenuItem><MenuItem value="draft">Draft</MenuItem><MenuItem value="published">Published</MenuItem></TextField>
          <TextField size="small" label="Search title" value={searchInput} onChange={(event) => setSearchInput(event.target.value)} sx={{ minWidth: 200 }} />
          <Button type="submit" variant="contained">Search</Button>
        </Stack>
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
