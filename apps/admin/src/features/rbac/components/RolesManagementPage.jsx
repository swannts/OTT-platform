'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useForm, useWatch } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Checkbox from '@mui/material/Checkbox';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import FormControlLabel from '@mui/material/FormControlLabel';
import IconButton from '@mui/material/IconButton';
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
import { Iconify } from 'src/components/iconify';
import { RowActionsMenu } from 'src/components/row-actions-menu';
import { TableSkeletonRows } from 'src/components/skeletons';
import { StatusChip } from 'src/components/status';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from '../permissions';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  clearSliceErrors,
  createRole,
  deleteRole,
  fetchPermissions,
  fetchRole,
  fetchRoles,
  selectRbac,
  updateRole,
} from 'src/store/slices/rbacSlice';
import { RbacPageHeader } from './RbacPageHeader';

const emptyForm = { title: '', description: '', is_active: true, permissions: [] };
const RoleSchema = zod.object({
  title: zod.string().trim().min(1, 'Role name is required.').max(191),
  description: zod.string().optional().default(''),
  is_active: zod.boolean().default(true),
  permissions: zod.array(zod.string()).default([]),
});

export function RolesManagementPage() {
  const dispatch = useAppDispatch();
  const {
    data: rolesResult,
    loading: rolesLoading,
    error: rolesError,
  } = useAppSelector((state) => selectRbac(state).roles);
  const {
    data: permissionsResult,
    loading: permissionsLoading,
    error: permissionsError,
  } = useAppSelector((state) => selectRbac(state).permissions);
  const { user, checkUserSession } = useAuthContext();
  const [page, setPage] = useState(0);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const [dialog, setDialog] = useState(false);
  const [history, setHistory] = useState(null);
  const [selected, setSelected] = useState(null);
  const [saving, setSaving] = useState(false);

  const filterMethods = useForm({ defaultValues: { search: '', scope: 'all' } });
  const roleMethods = useForm({ resolver: zodResolver(RoleSchema), defaultValues: emptyForm });
  const search = useWatch({ control: filterMethods.control, name: 'search' }) || '';
  const scope = useWatch({ control: filterMethods.control, name: 'scope' }) || 'all';
  const selectedPermissions = useWatch({ control: roleMethods.control, name: 'permissions' }) || [];

  const canCreateRoles = hasPermission(user, PERMISSIONS.ADMIN_ROLES_CREATE);
  const canUpdateRoles = hasPermission(user, PERMISSIONS.ADMIN_ROLES_UPDATE);
  const canViewPermissions = hasPermission(user, PERMISSIONS.ADMIN_PERMISSIONS_VIEW);
  const canManagePermissions = hasPermission(user, PERMISSIONS.ADMIN_PERMISSIONS_MANAGE);

  const roles = rolesResult?.data || [];
  const total = rolesResult?.meta?.total || 0;
  const permissionGroups = useMemo(
    () => (canViewPermissions ? permissionsResult?.groups || {} : {}),
    [canViewPermissions, permissionsResult]
  );
  const loading = rolesLoading || (canViewPermissions && permissionsLoading);
  const error = actionError || rolesError || (canViewPermissions ? permissionsError : '');

  const load = useCallback(() => {
    const tasks = [
      dispatch(
        fetchRoles({
          search,
          scope: scope === 'all' ? undefined : scope,
          page: page + 1,
          per_page: 25,
        })
      ),
    ];
    if (canViewPermissions) {
      tasks.push(dispatch(fetchPermissions()));
    }
    return Promise.all(tasks);
  }, [canViewPermissions, dispatch, page, scope, search]);

  useEffect(() => {
    load();
  }, [load]);

  const permissionOptions = useMemo(() => Object.entries(permissionGroups), [permissionGroups]);

  const startCreate = () => {
    setSelected(null);
    roleMethods.reset(emptyForm);
    setDialog(true);
  };

  const startEdit = (role) => {
    setSelected(role);
    roleMethods.reset({
      title: role.title,
      description: role.description || '',
      is_active: Boolean(role.is_active),
      permissions: role.permissions || [],
    });
    setDialog(true);
  };

  const togglePermission = (name) => {
    const current = roleMethods.getValues('permissions') || [];
    roleMethods.setValue(
      'permissions',
      current.includes(name)
        ? current.filter((permission) => permission !== name)
        : [...current, name],
    );
  };

  const toggleModule = (items) => {
    const names = items.map((permission) => permission.name);
    const current = roleMethods.getValues('permissions') || [];
    const allSelected = names.every((name) => current.includes(name));
    roleMethods.setValue(
      'permissions',
      allSelected
        ? current.filter((name) => !names.includes(name))
        : [...new Set([...current, ...names])],
    );
  };

  const save = roleMethods.handleSubmit(async (data) => {
    setSaving(true);
    setActionError('');
    try {
      const payload = {
        title: data.title,
        description: data.description,
        is_active: data.is_active,
      };
      if (canManagePermissions) payload.permissions = data.permissions;
      if (selected) await dispatch(updateRole({ id: selected.id, data: payload })).unwrap();
      else await dispatch(createRole(payload)).unwrap();
      setDialog(false);
      setNotice(selected ? 'Role updated.' : 'Role created.');
      await load();
      await checkUserSession();
    } catch (saveError) {
      setActionError(typeof saveError === 'string' ? saveError : saveError?.message || 'The role could not be saved.');
    } finally {
      setSaving(false);
    }
  });

  const removeRole = async (role) => {
    if (!window.confirm(`Delete the custom role “${role.title}”?`)) return;
    setActionError('');
    try {
      await dispatch(deleteRole(role.id)).unwrap();
      setNotice('Role deleted.');
      await load();
    } catch (deleteError) {
      setActionError(typeof deleteError === 'string' ? deleteError : deleteError?.message || 'The role could not be deleted.');
    }
  };

  const showHistory = async (role) => {
    try {
      setHistory(await dispatch(fetchRole(role.id)).unwrap());
    } catch (historyError) {
      setActionError(typeof historyError === 'string' ? historyError : historyError?.message || 'Role details could not be loaded.');
    }
  };

  return (
    <DashboardContent>
      <RbacPageHeader
        title="Administrative roles"
        description="Review staff roles and manage custom role permissions. System roles are protected."
        action={
          canCreateRoles ? (
            <Button
              variant="contained"
              startIcon={<Iconify icon="solar:add-circle-outline" />}
              onClick={startCreate}
            >
              Create role
            </Button>
          ) : null
        }
      />
      <Stack spacing={2}>
        {error && (
          <Alert
            severity="error"
            onClose={() => {
              setActionError('');
              dispatch(clearSliceErrors());
            }}
          >
            {error}
          </Alert>
        )}
        {notice && (
          <Alert severity="success" onClose={() => setNotice('')}>
            {notice}
          </Alert>
        )}
        <Card>
          <Form methods={filterMethods} onSubmit={(event) => event.preventDefault()}>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} sx={{ p: 2 }}>
              <Field.Text
                name="search"
                label="Search roles"
                size="small"
                fullWidth={false}
                onChange={(event) => {
                  filterMethods.setValue('search', event.target.value);
                  setPage(0);
                }}
              />
              <Field.Select
                name="scope"
                size="small"
                fullWidth={false}
                sx={{ minWidth: 160 }}
                onChange={(event) => {
                  filterMethods.setValue('scope', event.target.value);
                  setPage(0);
                }}
                aria-label="Filter roles"
              >
                <MenuItem value="all">All roles</MenuItem>
                <MenuItem value="system">System roles</MenuItem>
                <MenuItem value="custom">Custom roles</MenuItem>
              </Field.Select>
            </Stack>
          </Form>
          <TableContainer>
            <Table>
              <TableHead>
                <TableRow>
                  <TableCell>Role</TableCell>
                  <TableCell>Status</TableCell>
                  <TableCell>Permissions</TableCell>
                  <TableCell>Assigned staff</TableCell>
                  <TableCell align="right">Actions</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {loading && <TableSkeletonRows columns={5} rows={5} hasAvatar={false} hasAction statusCol={1} />}
                {!loading && roles.map((role) => (
                  <TableRow key={role.id} hover>
                    <TableCell>
                      <Typography variant="subtitle2">{role.title}</Typography>
                      <Typography variant="caption" color="text.secondary">
                        {role.name}
                      </Typography>
                    </TableCell>
                    <TableCell>
                      <Stack direction="row" spacing={1}>
                        <Chip
                          size="small"
                          label={role.is_system ? 'System' : 'Custom'}
                          variant="outlined"
                        />
                        <StatusChip status={role.is_active ? 'active' : 'inactive'} />
                      </Stack>
                    </TableCell>
                    <TableCell>{role.permissions?.length || 0}</TableCell>
                    <TableCell>{role.staff_count}</TableCell>
                    <TableCell align="right">
                      <RowActionsMenu>
                      <IconButton
                        aria-label={`View ${role.title} history`}
                        onClick={() => showHistory(role)}
                      >
                        <Iconify icon="solar:eye-outline" />
                      </IconButton>
                      {canUpdateRoles && !role.is_system && (
                        <IconButton
                          aria-label={`Edit ${role.title}`}
                          onClick={() => startEdit(role)}
                        >
                          <Iconify icon="solar:pen-outline" />
                        </IconButton>
                      )}
                      {hasPermission(user, PERMISSIONS.ADMIN_ROLES_DELETE) && !role.is_system && (
                        <IconButton
                          aria-label={`Delete ${role.title}`}
                          color="error"
                          onClick={() => removeRole(role)}
                        >
                          <Iconify icon="solar:trash-bin-trash-outline" />
                        </IconButton>
                      )}
                      </RowActionsMenu>
                    </TableCell>
                  </TableRow>
                ))}
                {!loading && roles.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={5} align="center">
                      No roles match your filters.
                    </TableCell>
                  </TableRow>
                )}
              </TableBody>
            </Table>
          </TableContainer>
          <TablePagination
            component="div"
            count={total}
            page={page}
            onPageChange={(_, nextPage) => {
              setPage(nextPage);
            }}
            rowsPerPage={25}
            rowsPerPageOptions={[25]}
          />
        </Card>
      </Stack>

      <Dialog open={dialog} onClose={() => setDialog(false)} fullWidth maxWidth="md">
        <Form methods={roleMethods} onSubmit={save}>
          <DialogTitle>{selected ? 'Edit custom role' : 'Create custom role'}</DialogTitle>
          <DialogContent dividers>
            <Stack spacing={2.5}>
              <Field.Text
                name="title"
                label="Role name *"
                inputProps={{ maxLength: 191 }}
              />
              <Field.Text
                name="description"
                multiline
                minRows={2}
                label="Description"
              />
              <Field.Checkbox
                name="is_active"
                label="Role is active"
              />
              {!canManagePermissions && (
                <Alert severity="info">
                  Your access does not include permission assignment. This role will have no
                  additional permissions.
                </Alert>
              )}
              {permissionOptions.map(([module, items]) => (
                <Box key={module} sx={{ p: 2, border: 1, borderColor: 'divider', borderRadius: 1 }}>
                  <FormControlLabel
                    control={
                      <Checkbox
                        checked={items.every((item) => selectedPermissions.includes(item.name))}
                        indeterminate={
                          items.some((item) => selectedPermissions.includes(item.name)) &&
                          !items.every((item) => selectedPermissions.includes(item.name))
                        }
                        disabled={!canManagePermissions}
                        onChange={() => toggleModule(items)}
                      />
                    }
                    label={
                      <Typography variant="subtitle2" sx={{ textTransform: 'capitalize' }}>
                        {module}
                      </Typography>
                    }
                  />
                  <Box
                    sx={{
                      display: 'grid',
                      gridTemplateColumns: { xs: '1fr', md: 'repeat(2, 1fr)' },
                      pl: 2,
                    }}
                  >
                    {items.map((permission) => (
                      <FormControlLabel
                        key={permission.name}
                        control={
                          <Checkbox
                            size="small"
                            disabled={!canManagePermissions}
                            checked={selectedPermissions.includes(permission.name)}
                            onChange={() => togglePermission(permission.name)}
                          />
                        }
                        label={
                          <Box>
                            <Typography variant="body2">{permission.name}</Typography>
                            <Typography variant="caption" color="text.secondary">
                              {permission.description}
                            </Typography>
                          </Box>
                        }
                      />
                    ))}
                  </Box>
                </Box>
              ))}
            </Stack>
          </DialogContent>
          <DialogActions>
            <Button onClick={() => setDialog(false)}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={saving}>
              {saving ? 'Saving…' : 'Save role'}
            </Button>
          </DialogActions>
        </Form>
      </Dialog>

      <Dialog open={Boolean(history)} onClose={() => setHistory(null)} fullWidth maxWidth="md">
        <DialogTitle>{history?.data?.title} details</DialogTitle>
        <DialogContent dividers>
          <Typography variant="subtitle2">
            Assigned staff ({history?.staff?.length || 0})
          </Typography>
          <Stack spacing={1} sx={{ my: 1 }}>
            {history?.staff?.map((person) => (
              <Typography key={person.id} variant="body2">
                {person.first_name} {person.last_name} · {person.email}
              </Typography>
            ))}
          </Stack>
          <Typography variant="subtitle2" sx={{ mt: 3 }}>
            Recent role history
          </Typography>
          <Stack spacing={1} sx={{ mt: 1 }}>
            {history?.history?.length ? (
              history.history.map((entry) => (
                <Typography key={entry.id} variant="body2">
                  {entry.action} ·{' '}
                  {new Date(entry.created_at).toLocaleString(undefined, { timeZone: 'UTC' })}
                </Typography>
              ))
            ) : (
              <Typography variant="body2" color="text.secondary">
                No recorded changes yet.
              </Typography>
            )}
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setHistory(null)}>Close</Button>
        </DialogActions>
      </Dialog>
    </DashboardContent>
  );
}
