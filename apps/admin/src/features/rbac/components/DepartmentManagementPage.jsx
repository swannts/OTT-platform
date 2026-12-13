'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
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

import { Form, Field } from 'src/components/hook-form';
import { TableSkeletonRows } from 'src/components/skeletons';
import { StatusChip, ActionButton } from 'src/components/status';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  clearSliceErrors,
  createDepartment,
  fetchDepartment,
  fetchDepartmentOptions,
  fetchDepartments,
  fetchDepartmentStaffOptions,
  selectRbac,
  updateDepartment,
} from 'src/store/slices/rbacSlice';
import { RbacPageHeader } from './RbacPageHeader';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const blank = { name: '', slug: '', description: '', parent_id: '', status: 'active', staff: [], reason: '' };
const slugify = (value) => value.trim().toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
const errorMessage = (error) => (typeof error === 'string' ? error : error?.message || 'The department could not be saved.');

const DepartmentSchema = zod.object({
  name: zod.string().trim().min(2, 'Department name must be at least 2 characters.').max(120),
  slug: zod.string().trim().min(1, 'Slug is required.').max(140),
  description: zod.string().max(4000).optional().default(''),
  parent_id: zod.union([zod.string(), zod.number()]).optional().default(''),
  staff: zod.array(zod.any()).default([]),
  status: zod.string().default('active'),
  reason: zod.string().trim().min(5, 'Reason must be at least 5 characters.').max(500),
});

export function DepartmentManagementPage() {
  const dispatch = useAppDispatch();
  const { data: departmentsResult, loading, error: fetchError } = useAppSelector((state) => selectRbac(state).departments);
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.ADMIN_DEPARTMENTS_VIEW) || hasPermission(user, PERMISSIONS.ADMIN_DEPARTMENTS_MANAGE);
  const canManage = hasPermission(user, PERMISSIONS.ADMIN_DEPARTMENTS_MANAGE);
  const rows = departmentsResult?.data || [];
  const meta = departmentsResult?.meta || { current_page: 1, last_page: 1, total: 0 };
  const [parentOptions, setParentOptions] = useState([]);
  const [search, setSearch] = useState('');
  const [active, setActive] = useState('1');
  const [page, setPage] = useState(0);
  const [saving, setSaving] = useState(false);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const error = actionError || fetchError;
  const [editor, setEditor] = useState(null);
  const [staffSearch, setStaffSearch] = useState('');
  const [staffOptions, setStaffOptions] = useState([]);

  const filterMethods = useForm({ defaultValues: { search: '', active: '1' } });
  const editorMethods = useForm({ resolver: zodResolver(DepartmentSchema), defaultValues: blank });
  const selectedStaff = editorMethods.watch('staff') || [];
  const watchedName = editorMethods.watch('name');
  const watchedSlug = editorMethods.watch('slug');
  const watchedReason = editorMethods.watch('reason');

  const load = useCallback(async () => {
    if (!canView) return;
    await Promise.all([
      dispatch(
        fetchDepartments({
          page: page + 1,
          per_page: 25,
          ...(search.trim().length >= 2 ? { search: search.trim() } : {}),
          ...(active ? { active } : {}),
        })
      ),
      dispatch(fetchDepartmentOptions({ per_page: 100, active: '1' }))
        .unwrap()
        .then((parentResult) => setParentOptions(parentResult.data || []))
        .catch(() => {}),
    ]);
  }, [active, canView, dispatch, page, search]);

  useEffect(() => { load(); }, [load]);

  useEffect(() => {
    if (!editor || !canManage) return undefined;
    let current = true;
    const timer = setTimeout(async () => {
      try {
        const result = await dispatch(fetchDepartmentStaffOptions(staffSearch.trim() ? { search: staffSearch.trim() } : {})).unwrap();
        if (current) setStaffOptions((previous) => [...new Map([...previous, ...selectedStaff, ...(result.data || [])].map((person) => [person.id, person])).values()]);
      } catch (cause) {
        if (current) setActionError(errorMessage(cause));
      }
    }, 200);
    return () => { current = false; clearTimeout(timer); };
  }, [canManage, editor, selectedStaff, staffSearch]);

  const parents = useMemo(() => parentOptions.filter((row) => row.id !== editor?.id), [editor?.id, parentOptions]);
  const openCreate = () => { setEditor('new'); editorMethods.reset(blank); setStaffSearch(''); setActionError(''); };

  const openEdit = async (row) => {
    setActionError('');
    try {
      const result = await dispatch(fetchDepartment(row.id)).unwrap();
      const department = result.data;
      const members = department.staff || [];
      setStaffOptions((current) => [...new Map([...current, ...members].map((person) => [person.id, person])).values()]);
      editorMethods.reset({
        name: department.name,
        slug: department.slug,
        description: department.description || '',
        parent_id: department.parent_id || '',
        status: department.is_active ? 'active' : 'inactive',
        staff: members,
        reason: '',
      });
      setEditor(department);
    } catch (cause) { setActionError(errorMessage(cause)); }
  };

  const save = editorMethods.handleSubmit(async (formData) => {
    setSaving(true); setActionError(''); setNotice('');
    const payload = {
      name: formData.name,
      slug: formData.slug || slugify(formData.name),
      description: formData.description,
      parent_id: formData.parent_id || null,
      is_active: formData.status === 'active',
      staff_ids: (formData.staff || []).map((person) => person.id),
      reason: formData.reason,
    };
    try {
      if (editor === 'new') await dispatch(createDepartment(payload)).unwrap();
      else await dispatch(updateDepartment({ id: editor.id, data: payload })).unwrap();
      setEditor(null); setNotice('Department details and staff assignments were saved.'); await load();
    } catch (cause) { setActionError(errorMessage(cause)); }
    finally { setSaving(false); }
  });

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view department information.</Alert></DashboardContent>;

  return <DashboardContent>
    <Stack spacing={2.5}>
      <RbacPageHeader title="Departments" description="Organize active administrative staff into a simple reporting hierarchy." action={canManage ? <Button variant="contained" onClick={openCreate}>Add department</Button> : null} />
      {error && <Alert severity="error" onClose={() => { setActionError(''); dispatch(clearSliceErrors()); }}>{error}</Alert>}
      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      <Card sx={{ p: 2 }}>
        <Form methods={filterMethods} onSubmit={(event) => event.preventDefault()}>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
            <Field.Text
              name="search"
              size="small"
              label="Search departments"
              onChange={(event) => {
                filterMethods.setValue('search', event.target.value);
                setSearch(event.target.value);
                setPage(0);
              }}
            />
            <Field.Select
              name="active"
              size="small"
              label="Status"
              fullWidth={false}
              onChange={(event) => {
                filterMethods.setValue('active', event.target.value);
                setActive(event.target.value);
                setPage(0);
              }}
              inputProps={{ 'aria-label': 'Department status' }}
              sx={{ minWidth: 160 }}
            >
              <MenuItem value="1">Active</MenuItem><MenuItem value="0">Inactive</MenuItem><MenuItem value="">All departments</MenuItem>
            </Field.Select>
          </Stack>
        </Form>
      </Card>
      <TableContainer component={Card}>
        <Table size="small"><TableHead><TableRow><TableCell>Department</TableCell><TableCell>Reports to</TableCell><TableCell>Staff</TableCell><TableCell>Status</TableCell>{canManage && <TableCell align="right">Actions</TableCell>}</TableRow></TableHead>
          <TableBody>
            {loading && <TableSkeletonRows columns={canManage ? 5 : 4} rows={5} hasAvatar={false} hasAction={canManage} statusCol={3} />}
            {!loading && rows.map((row) => <TableRow hover key={row.id}>
              <TableCell><Typography variant="subtitle2">{row.name}</Typography><Typography variant="caption" color="text.secondary">{row.slug}</Typography></TableCell>
              <TableCell>{row.parent_name || 'Top level'}</TableCell><TableCell>{row.staff_count}</TableCell><TableCell><StatusChip status={row.is_active ? 'active' : 'inactive'} /></TableCell>
              {canManage && <TableCell align="right"><RowActionsMenu><ActionButton action="edit" onClick={() => openEdit(row)}>Edit</ActionButton></RowActionsMenu></TableCell>}
            </TableRow>)}
            {!loading && rows.length === 0 && <TableRow><TableCell colSpan={canManage ? 5 : 4} align="center"><Typography color="text.secondary" sx={{ py: 4 }}>No departments found.</Typography></TableCell></TableRow>}
          </TableBody>
        </Table>
        <TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, value) => setPage(value)} />
      </TableContainer>
    </Stack>

    <Dialog open={Boolean(editor)} onClose={() => !saving && setEditor(null)} fullWidth maxWidth="sm">
      <Form methods={editorMethods} onSubmit={save}>
        <DialogTitle>{editor === 'new' ? 'Create department' : 'Edit department'}</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Field.Text
            name="name"
            required
            label="Department name"
            onChange={(event) => {
              const nextName = event.target.value;
              const prevName = editorMethods.getValues('name');
              const currentSlug = editorMethods.getValues('slug');
              editorMethods.setValue('name', nextName, { shouldValidate: true });
              if (currentSlug === slugify(prevName)) {
                editorMethods.setValue('slug', slugify(nextName), { shouldValidate: true });
              }
            }}
            inputProps={{ maxLength: 120 }}
          />
          <Field.Text
            name="slug"
            required
            label="Slug"
            onChange={(event) => editorMethods.setValue('slug', slugify(event.target.value), { shouldValidate: true })}
            inputProps={{ maxLength: 140 }}
          />
          <Field.Text name="description" multiline minRows={2} label="Description" inputProps={{ maxLength: 4000 }} />
          <Field.Select name="parent_id" label="Parent department">
            <MenuItem value="">No parent</MenuItem>{parents.map((parent) => <MenuItem key={parent.id} value={parent.id}>{parent.name}</MenuItem>)}
          </Field.Select>
          <Field.Autocomplete
            name="staff"
            multiple
            options={staffOptions}
            inputValue={staffSearch}
            onInputChange={(_, value) => setStaffSearch(value)}
            getOptionLabel={(option) => `${option.name} · ${option.email}`}
            isOptionEqualToValue={(option, value) => option.id === value.id}
            label="Active staff"
            helperText="Search and select staff members for this department."
          />
          <Field.Select name="status" label="Status">
            <MenuItem value="active">Active</MenuItem><MenuItem value="inactive">Inactive</MenuItem>
          </Field.Select>
          <Field.Text name="reason" required multiline minRows={2} label="Reason for this change" inputProps={{ minLength: 5, maxLength: 500 }} />
        </Stack></DialogContent>
        <DialogActions><Button onClick={() => setEditor(null)} disabled={saving}>Cancel</Button><Button type="submit" variant="contained" disabled={saving || (watchedName || '').trim().length < 2 || !watchedSlug || (watchedReason || '').trim().length < 5}>Save department</Button></DialogActions>
      </Form>
    </Dialog>
  </DashboardContent>;
}
