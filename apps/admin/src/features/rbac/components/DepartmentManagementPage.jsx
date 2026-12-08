'use client';

import { useCallback, useEffect, useMemo, useState } from 'react';
import Alert from '@mui/material/Alert';
import Autocomplete from '@mui/material/Autocomplete';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import MenuItem from '@mui/material/MenuItem';
import Select from '@mui/material/Select';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { rbacApi } from '../api/rbac.api';
import { RbacPageHeader } from './RbacPageHeader';

const blank = { name: '', slug: '', description: '', parent_id: '', is_active: true, staff_ids: [], reason: '' };
const slugify = (value) => value.trim().toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
const errorMessage = (error) => error.response?.data?.message || 'The department could not be saved.';

export function DepartmentManagementPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'admin.departments.view') || hasPermission(user, 'admin.departments.manage');
  const canManage = hasPermission(user, 'admin.departments.manage');
  const [rows, setRows] = useState([]);
  const [parentOptions, setParentOptions] = useState([]);
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
  const [search, setSearch] = useState('');
  const [active, setActive] = useState('1');
  const [page, setPage] = useState(0);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editor, setEditor] = useState(null);
  const [form, setForm] = useState(blank);
  const [staffSearch, setStaffSearch] = useState('');
  const [staffOptions, setStaffOptions] = useState([]);
  const [selectedStaff, setSelectedStaff] = useState([]);

  const load = useCallback(async () => {
    if (!canView) return;
    setLoading(true);
    try {
      const [result, parentResult] = await Promise.all([
        rbacApi.listDepartments({ page: page + 1, per_page: 25, ...(search.trim().length >= 2 ? { search: search.trim() } : {}), ...(active ? { active } : {}) }),
        rbacApi.listDepartments({ per_page: 100, active: '1' }),
      ]);
      setRows(result.data || []);
      setParentOptions(parentResult.data || []);
      setMeta(result.meta || { current_page: 1, last_page: 1, total: 0 });
      setError('');
    } catch (cause) {
      setError(errorMessage(cause));
    } finally {
      setLoading(false);
    }
  }, [active, canView, page, search]);

  useEffect(() => { load(); }, [load]);

  useEffect(() => {
    if (!editor || !canManage) return undefined;
    let current = true;
    const timer = setTimeout(async () => {
      try {
        const result = await rbacApi.departmentStaffOptions(staffSearch.trim() ? { search: staffSearch.trim() } : {});
        if (current) setStaffOptions((previous) => [...new Map([...previous, ...selectedStaff, ...(result.data || [])].map((person) => [person.id, person])).values()]);
      } catch (cause) {
        if (current) setError(errorMessage(cause));
      }
    }, 200);
    return () => { current = false; clearTimeout(timer); };
  }, [canManage, editor, selectedStaff, staffSearch]);

  const parents = useMemo(() => parentOptions.filter((row) => row.id !== editor?.id), [editor?.id, parentOptions]);
  const openCreate = () => { setEditor('new'); setForm(blank); setSelectedStaff([]); setStaffSearch(''); setError(''); };

  const openEdit = async (row) => {
    setError('');
    try {
      const result = await rbacApi.getDepartment(row.id);
      const department = result.data;
      const members = department.staff || [];
      setStaffOptions((current) => [...new Map([...current, ...members].map((person) => [person.id, person])).values()]);
      setSelectedStaff(members);
      setForm({ name: department.name, slug: department.slug, description: department.description || '', parent_id: department.parent_id || '', is_active: department.is_active, staff_ids: members.map((person) => person.id), reason: '' });
      setEditor(department);
    } catch (cause) { setError(errorMessage(cause)); }
  };

  const save = async (event) => {
    event.preventDefault();
    setSaving(true); setError(''); setNotice('');
    const payload = { ...form, slug: form.slug || slugify(form.name), parent_id: form.parent_id || null, staff_ids: selectedStaff.map((person) => person.id) };
    try {
      if (editor === 'new') await rbacApi.createDepartment(payload);
      else await rbacApi.updateDepartment(editor.id, payload);
      setEditor(null); setNotice('Department details and staff assignments were saved.'); await load();
    } catch (cause) { setError(errorMessage(cause)); }
    finally { setSaving(false); }
  };

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view department information.</Alert></DashboardContent>;

  return <DashboardContent>
    <Stack spacing={2.5}>
      <RbacPageHeader title="Departments" description="Organize active administrative staff into a simple reporting hierarchy." action={canManage ? <Button variant="contained" onClick={openCreate}>Add department</Button> : null} />
      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      <Card sx={{ p: 2 }}><Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
        <TextField size="small" label="Search departments" value={search} onChange={(event) => { setSearch(event.target.value); setPage(0); }} fullWidth />
        <Select size="small" value={active} onChange={(event) => { setActive(event.target.value); setPage(0); }} sx={{ minWidth: 160 }} aria-label="Department status">
          <MenuItem value="1">Active</MenuItem><MenuItem value="0">Inactive</MenuItem><MenuItem value="">All departments</MenuItem>
        </Select>
      </Stack></Card>
      <TableContainer component={Card}>
        <Table size="small"><TableHead><TableRow><TableCell>Department</TableCell><TableCell>Reports to</TableCell><TableCell>Staff</TableCell><TableCell>Status</TableCell>{canManage && <TableCell align="right">Actions</TableCell>}</TableRow></TableHead>
          <TableBody>
            {loading && <TableRow><TableCell colSpan={canManage ? 5 : 4} align="center" sx={{ py: 4 }}>Loading departments…</TableCell></TableRow>}
            {!loading && rows.map((row) => <TableRow hover key={row.id}>
              <TableCell><Typography variant="subtitle2">{row.name}</Typography><Typography variant="caption" color="text.secondary">{row.slug}</Typography></TableCell>
              <TableCell>{row.parent_name || 'Top level'}</TableCell><TableCell>{row.staff_count}</TableCell><TableCell><Chip size="small" color={row.is_active ? 'success' : 'default'} label={row.is_active ? 'Active' : 'Inactive'} /></TableCell>
              {canManage && <TableCell align="right"><Button size="small" onClick={() => openEdit(row)}>Edit</Button></TableCell>}
            </TableRow>)}
            {!loading && rows.length === 0 && <TableRow><TableCell colSpan={canManage ? 5 : 4} align="center"><Typography color="text.secondary" sx={{ py: 4 }}>No departments found.</Typography></TableCell></TableRow>}
          </TableBody>
        </Table>
        <TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, value) => setPage(value)} />
      </TableContainer>
    </Stack>

    <Dialog open={Boolean(editor)} onClose={() => !saving && setEditor(null)} fullWidth maxWidth="sm">
      <form onSubmit={save}>
        <DialogTitle>{editor === 'new' ? 'Create department' : 'Edit department'}</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <TextField required label="Department name" value={form.name} onChange={(event) => setForm((current) => ({ ...current, name: event.target.value, slug: current.slug === slugify(current.name) ? slugify(event.target.value) : current.slug }))} inputProps={{ maxLength: 120 }} />
          <TextField required label="Slug" value={form.slug} onChange={(event) => setForm((current) => ({ ...current, slug: slugify(event.target.value) }))} inputProps={{ maxLength: 140 }} />
          <TextField multiline minRows={2} label="Description" value={form.description} onChange={(event) => setForm((current) => ({ ...current, description: event.target.value }))} inputProps={{ maxLength: 4000 }} />
          <TextField select label="Parent department" value={form.parent_id} onChange={(event) => setForm((current) => ({ ...current, parent_id: event.target.value }))}>
            <MenuItem value="">No parent</MenuItem>{parents.map((parent) => <MenuItem key={parent.id} value={parent.id}>{parent.name}</MenuItem>)}
          </TextField>
          <Autocomplete multiple options={staffOptions} value={selectedStaff} inputValue={staffSearch} onInputChange={(_, value) => setStaffSearch(value)} onChange={(_, value) => setSelectedStaff(value)} getOptionLabel={(option) => `${option.name} · ${option.email}`} isOptionEqualToValue={(option, value) => option.id === value.id} renderInput={(params) => <TextField {...params} label="Active staff" helperText="Search and select staff members for this department." />} />
          <TextField select label="Status" value={form.is_active ? 'active' : 'inactive'} onChange={(event) => setForm((current) => ({ ...current, is_active: event.target.value === 'active' }))}>
            <MenuItem value="active">Active</MenuItem><MenuItem value="inactive">Inactive</MenuItem>
          </TextField>
          <TextField required multiline minRows={2} label="Reason for this change" value={form.reason} onChange={(event) => setForm((current) => ({ ...current, reason: event.target.value }))} inputProps={{ minLength: 5, maxLength: 500 }} />
        </Stack></DialogContent>
        <DialogActions><Button onClick={() => setEditor(null)} disabled={saving}>Cancel</Button><Button type="submit" variant="contained" disabled={saving || form.name.trim().length < 2 || !form.slug || form.reason.trim().length < 5}>Save department</Button></DialogActions>
      </form>
    </Dialog>
  </DashboardContent>;
}
