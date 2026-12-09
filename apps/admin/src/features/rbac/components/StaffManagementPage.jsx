'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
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
import Stack from '@mui/material/Stack';
import Switch from '@mui/material/Switch';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TablePagination from '@mui/material/TablePagination';
import TableRow from '@mui/material/TableRow';
import { Form, Field } from 'src/components/hook-form';
import { Iconify } from 'src/components/iconify';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { rbacApi } from '../api/rbac.api';
import { PERMISSIONS, hasPermission } from '../permissions';
import { RbacPageHeader } from './RbacPageHeader';

const InviteSchema = zod.object({
  email: zod.string().trim().min(1, 'Work email is required.').email('Enter a valid email address.'),
  role_names: zod.array(zod.string()).min(1, 'Select at least one role.'),
  current_password: zod.string().optional().default(''),
});

const StaffRolesSchema = zod.object({
  role_names: zod.array(zod.string()).default([]),
  current_password: zod.string().optional().default(''),
});

export function StaffManagementPage() {
  const { user } = useAuthContext();
  const [staff, setStaff] = useState([]);
  const [roles, setRoles] = useState([]);
  const [page, setPage] = useState(0);
  const [total, setTotal] = useState(0);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [inviteOpen, setInviteOpen] = useState(false);
  const [roleEditor, setRoleEditor] = useState(null);
  const [permissionViewer, setPermissionViewer] = useState(null);
  const [permissionList, setPermissionList] = useState([]);

  const filterMethods = useForm({ defaultValues: { search: '' } });
  const inviteMethods = useForm({
    resolver: zodResolver(InviteSchema),
    defaultValues: { email: '', role_names: [], current_password: '' },
  });
  const roleEditorMethods = useForm({
    resolver: zodResolver(StaffRolesSchema),
    defaultValues: { role_names: [], current_password: '' },
  });
  const search = useWatch({ control: filterMethods.control, name: 'search' }) || '';
  const inviteEmail = useWatch({ control: inviteMethods.control, name: 'email' }) || '';
  const inviteRoleNames = useWatch({ control: inviteMethods.control, name: 'role_names' }) || [];
  const editorRoleNames = useWatch({ control: roleEditorMethods.control, name: 'role_names' }) || [];

  const canInvite = hasPermission(user, PERMISSIONS.ADMIN_STAFF_INVITE);
  const canUpdateRoles = hasPermission(user, PERMISSIONS.ADMIN_STAFF_ROLES_UPDATE);
  const canUpdateStatus = hasPermission(user, PERMISSIONS.ADMIN_STAFF_STATUS_UPDATE);
  const canRevokeSessions = hasPermission(user, PERMISSIONS.ADMIN_STAFF_SESSIONS_REVOKE);

  const load = useCallback(async () => {
    return Promise.all([
      rbacApi.listStaff({ search, page: page + 1, per_page: 25 }),
      hasPermission(user, PERMISSIONS.ADMIN_ROLES_VIEW)
        ? rbacApi.listRoles({ per_page: 100, active: true })
        : Promise.resolve({ data: [] }),
    ]);
  }, [page, search, user]);

  useEffect(() => {
    let active = true;
    load()
      .then(([staffResponse, roleResponse]) => {
        if (!active) return;
        setStaff(staffResponse.data || []);
        setTotal(staffResponse.meta?.total || 0);
        setRoles((roleResponse.data || []).filter((role) => role.is_active));
        setError('');
      })
      .catch((loadError) => {
        if (active) setError(loadError.message || 'Staff could not be loaded.');
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [load]);

  const openRoleEditor = (person) => {
    setRoleEditor(person);
    roleEditorMethods.reset({
      role_names: person.roles.map((role) => role.name),
      current_password: '',
    });
  };

  const changeRole = (name, checked) => {
    const current = roleEditorMethods.getValues('role_names') || [];
    roleEditorMethods.setValue(
      'role_names',
      checked ? [...new Set([...current, name])] : current.filter((role) => role !== name),
    );
  };

  const submitInvite = inviteMethods.handleSubmit(async (data) => {
    if (data.role_names.includes('super-admin') && !data.current_password) {
      inviteMethods.setError('current_password', { message: 'Re-enter your password to grant Super Admin.' });
      return;
    }
    setError('');
    try {
      await rbacApi.inviteStaff(data);
      setInviteOpen(false);
      inviteMethods.reset({ email: '', role_names: [], current_password: '' });
      setNotice('Invitation sent. It expires after 48 hours.');
    } catch (inviteError) {
      setError(inviteError.message || 'The invitation could not be sent.');
    }
  });

  const saveRoles = roleEditorMethods.handleSubmit(async (data) => {
    const needsPassword =
      data.role_names.includes('super-admin') ||
      roleEditor?.roles?.some((role) => role.name === 'super-admin');
    if (needsPassword && !data.current_password) {
      roleEditorMethods.setError('current_password', { message: 'Re-enter your password for Super Admin access changes.' });
      return;
    }
    setLoading(true);
    setError('');
    try {
      await rbacApi.updateStaffRoles(roleEditor.id, {
        role_names: data.role_names,
        current_password: data.current_password || undefined,
      });
      setRoleEditor(null);
      setNotice('Staff roles updated.');
      const [staffResponse, roleResponse] = await load();
      setStaff(staffResponse.data || []);
      setTotal(staffResponse.meta?.total || 0);
      setRoles((roleResponse.data || []).filter((role) => role.is_active));
      setLoading(false);
    } catch (roleError) {
      setError(roleError.message || 'Staff roles could not be updated.');
      setLoading(false);
    }
  });

  const updateStatus = async (person) => {
    setLoading(true);
    setError('');
    try {
      await rbacApi.updateStaffStatus(person.id, { active: !person.active });
      setNotice(person.active ? 'Staff account deactivated.' : 'Staff account activated.');
      const [staffResponse, roleResponse] = await load();
      setStaff(staffResponse.data || []);
      setTotal(staffResponse.meta?.total || 0);
      setRoles((roleResponse.data || []).filter((role) => role.is_active));
      setLoading(false);
    } catch (statusError) {
      setError(statusError.message || 'Staff status could not be changed.');
      setLoading(false);
    }
  };

  const revokeSessions = async (person) => {
    if (!window.confirm(`Revoke all sessions for ${person.name}?`)) return;
    try {
      await rbacApi.revokeStaffSessions(person.id);
      setNotice('Staff sessions revoked.');
    } catch (sessionError) {
      setError(sessionError.message || 'Sessions could not be revoked.');
    }
  };

  const showPermissions = async (person) => {
    try {
      const response = await rbacApi.getStaffPermissions(person.id);
      setPermissionViewer({ person, permissions: response.data || [] });
    } catch (permissionError) {
      setError(permissionError.message || 'Effective permissions could not be loaded.');
    }
  };

  const inviteHasSuperAdmin = inviteRoleNames.includes('super-admin');
  const editorHasSuperAdmin =
    editorRoleNames.includes('super-admin') ||
    roleEditor?.roles?.some((role) => role.name === 'super-admin');

  return (
    <DashboardContent>
      <RbacPageHeader
        title="Staff access"
        description="Invite staff, review effective access, and control administrative sessions. Customer accounts are excluded."
        action={
          canInvite ? (
            <Button
              variant="contained"
              startIcon={<Iconify icon="solar:user-plus-outline" />}
              onClick={() => {
                inviteMethods.reset({ email: '', role_names: [], current_password: '' });
                setInviteOpen(true);
              }}
            >
              Invite staff
            </Button>
          ) : null
        }
      />
      <Stack spacing={2}>
        {error && (
          <Alert severity="error" onClose={() => setError('')}>
            {error}
          </Alert>
        )}
        {notice && (
          <Alert severity="success" onClose={() => setNotice('')}>
            {notice}
          </Alert>
        )}
        <Card>
          <Box sx={{ p: 2 }}>
            <Form methods={filterMethods} onSubmit={(event) => event.preventDefault()}>
              <Field.Text
                name="search"
                size="small"
                label="Search staff"
                fullWidth={false}
                onChange={(event) => {
                  setLoading(true);
                  setError('');
                  filterMethods.setValue('search', event.target.value);
                  setPage(0);
                }}
              />
            </Form>
          </Box>
          <TableContainer>
            <Table>
              <TableHead>
                <TableRow>
                  <TableCell>Staff member</TableCell>
                  <TableCell>Roles</TableCell>
                  <TableCell>Status</TableCell>
                  <TableCell align="right">Actions</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {staff.map((person) => (
                  <TableRow key={person.id} hover>
                    <TableCell>
                      <Box sx={{ fontWeight: 600 }}>{person.name}</Box>
                      <Box sx={{ color: 'text.secondary', typography: 'caption' }}>
                        {person.email}
                      </Box>
                    </TableCell>
                    <TableCell>
                      <Stack direction="row" spacing={0.5} useFlexGap flexWrap="wrap">
                        {person.roles.map((role) => (
                          <Chip key={role.name} size="small" label={role.title} />
                        ))}
                      </Stack>
                    </TableCell>
                    <TableCell>
                      <Chip
                        size="small"
                        label={person.active ? 'Active' : 'Inactive'}
                        color={person.active ? 'success' : 'default'}
                      />
                    </TableCell>
                    <TableCell align="right">
                      <IconButton
                        aria-label={`View effective permissions for ${person.name}`}
                        onClick={() => showPermissions(person)}
                      >
                        <Iconify icon="solar:shield-keyhole-outline" />
                      </IconButton>
                      {canUpdateRoles && (
                        <Button size="small" onClick={() => openRoleEditor(person)}>
                          Roles
                        </Button>
                      )}
                      {canUpdateStatus && (
                        <Button
                          size="small"
                          color={person.active ? 'warning' : 'success'}
                          onClick={() => updateStatus(person)}
                        >
                          {person.active ? 'Deactivate' : 'Activate'}
                        </Button>
                      )}
                      {canRevokeSessions && (
                        <Button size="small" color="error" onClick={() => revokeSessions(person)}>
                          Revoke sessions
                        </Button>
                      )}
                    </TableCell>
                  </TableRow>
                ))}
                {!loading && staff.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={4} align="center">
                      No staff accounts found.
                    </TableCell>
                  </TableRow>
                )}
                {loading && (
                  <TableRow>
                    <TableCell colSpan={4} align="center">
                      Loading staff…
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
              setLoading(true);
              setError('');
              setPage(nextPage);
            }}
            rowsPerPage={25}
            rowsPerPageOptions={[25]}
          />
        </Card>
      </Stack>

      <Dialog open={inviteOpen} onClose={() => setInviteOpen(false)} fullWidth maxWidth="sm">
        <Form methods={inviteMethods} onSubmit={submitInvite}>
          <DialogTitle>Invite staff member</DialogTitle>
          <DialogContent dividers>
            <Stack spacing={2}>
              <Field.Text
                name="email"
                type="email"
                label="Work email *"
              />
              <Box>
                <Box sx={{ mb: 1, typography: 'subtitle2' }}>Assign roles</Box>
                {roles.map((role) => (
                  <FormControlLabel
                    key={role.name}
                    control={
                      <Checkbox
                        checked={inviteRoleNames.includes(role.name)}
                        onChange={(event) =>
                          inviteMethods.setValue(
                            'role_names',
                            event.target.checked
                              ? [...inviteRoleNames, role.name]
                              : inviteRoleNames.filter((name) => name !== role.name),
                          )
                        }
                      />
                    }
                    label={role.title}
                  />
                ))}
              </Box>
              {inviteHasSuperAdmin && (
                <Field.Text
                  name="current_password"
                  type="password"
                  label="Re-enter your password to grant Super Admin *"
                />
              )}
              <Alert severity="info">
                The invitation link is single-use and expires in 48 hours. The account is created
                only after the invitee sets a password.
              </Alert>
            </Stack>
          </DialogContent>
          <DialogActions>
            <Button onClick={() => setInviteOpen(false)}>Cancel</Button>
            <Button
              type="submit"
              variant="contained"
              disabled={!inviteEmail || inviteRoleNames.length === 0}
            >
              Send invitation
            </Button>
          </DialogActions>
        </Form>
      </Dialog>

      <Dialog
        open={Boolean(roleEditor)}
        onClose={() => setRoleEditor(null)}
        fullWidth
        maxWidth="sm"
      >
        <Form methods={roleEditorMethods} onSubmit={saveRoles}>
          <DialogTitle>Administrative roles</DialogTitle>
          <DialogContent dividers>
            <Stack spacing={1}>
              {roles.map((role) => (
                <FormControlLabel
                  key={role.name}
                  control={
                    <Checkbox
                      checked={editorRoleNames.includes(role.name)}
                      onChange={(event) => changeRole(role.name, event.target.checked)}
                    />
                  }
                  label={role.title}
                />
              ))}
            </Stack>
            {editorHasSuperAdmin && (
              <Field.Text
                name="current_password"
                sx={{ mt: 2 }}
                type="password"
                label="Re-enter your password for Super Admin access changes *"
              />
            )}
          </DialogContent>
          <DialogActions>
            <Button onClick={() => setRoleEditor(null)}>Cancel</Button>
            <Button type="submit" variant="contained">
              Save roles
            </Button>
          </DialogActions>
        </Form>
      </Dialog>

      <Dialog
        open={Boolean(permissionViewer)}
        onClose={() => setPermissionViewer(null)}
        fullWidth
        maxWidth="md"
      >
        <DialogTitle>Effective permissions · {permissionViewer?.person?.name}</DialogTitle>
        <DialogContent dividers>
          <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap">
            {permissionViewer?.permissions?.map((permission) => (
              <Chip
                key={permission.name}
                color={permission.direct ? 'primary' : 'default'}
                label={permission.name}
                title={permission.description}
              />
            ))}
          </Stack>
        </DialogContent>
        <DialogActions>
          <Button onClick={() => setPermissionViewer(null)}>Close</Button>
        </DialogActions>
      </Dialog>
    </DashboardContent>
  );
}
