'use client';

import { useEffect, useMemo } from 'react';
import { useForm, useWatch } from 'react-hook-form';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { TableSkeletonRows } from 'src/components/skeletons';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import { fetchPermissions, selectRbac } from 'src/store/slices/rbacSlice';
import { RbacPageHeader } from './RbacPageHeader';

export function PermissionsManagementPage() {
  const dispatch = useAppDispatch();
  const { data: permissionsResult, loading, error } = useAppSelector((state) => selectRbac(state).permissions);
  const permissions = useMemo(() => permissionsResult?.data || [], [permissionsResult]);
  const filterMethods = useForm({ defaultValues: { search: '', module: 'all' } });
  const search = useWatch({ control: filterMethods.control, name: 'search' }) || '';
  const selectedModule = useWatch({ control: filterMethods.control, name: 'module' }) || 'all';

  useEffect(() => {
    const searchTerm = search.trim();
    dispatch(
      fetchPermissions({
        ...(searchTerm ? { search: searchTerm } : {}),
        ...(selectedModule !== 'all' ? { module: selectedModule } : {}),
      })
    );
  }, [dispatch, selectedModule, search]);

  const modules = useMemo(
    () => [...new Set(permissions.map((permission) => permission.module))],
    [permissions]
  );

  return (
    <DashboardContent>
      <RbacPageHeader
        title="Permission catalog"
        description="Recognized permissions are defined by the backend registry. New arbitrary permission strings cannot be created here."
      />
      <Stack spacing={2}>
        {error && <Alert severity="error">{error}</Alert>}
        <Card>
          <Form methods={filterMethods} onSubmit={(event) => event.preventDefault()}>
            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2} sx={{ p: 2 }}>
              <Field.Text
                name="search"
                size="small"
                label="Search permissions"
                fullWidth={false}
                onChange={(event) => {
                  filterMethods.setValue('search', event.target.value);
                }}
              />
              <Field.Select
                name="module"
                size="small"
                fullWidth={false}
                sx={{ minWidth: 160 }}
                aria-label="Filter by module"
                onChange={(event) => {
                  filterMethods.setValue('module', event.target.value);
                }}
              >
                <MenuItem value="all">All modules</MenuItem>
                {modules.map((name) => (
                  <MenuItem key={name} value={name}>
                    {name}
                  </MenuItem>
                ))}
              </Field.Select>
            </Stack>
          </Form>
          <TableContainer>
            <Table>
              <TableHead>
                <TableRow>
                  <TableCell>Permission</TableCell>
                  <TableCell>Description</TableCell>
                  <TableCell>Module</TableCell>
                  <TableCell>Assigned roles</TableCell>
                </TableRow>
              </TableHead>
              <TableBody>
                {loading && <TableSkeletonRows columns={4} rows={5} hasAvatar={false} hasAction={false} statusCol={2} />}
                {!loading && permissions.map((permission) => (
                  <TableRow key={permission.name} hover>
                    <TableCell>
                      <Typography variant="subtitle2" sx={{ fontFamily: 'monospace' }}>
                        {permission.name}
                      </Typography>
                    </TableCell>
                    <TableCell>{permission.description}</TableCell>
                    <TableCell>
                      <Chip size="small" label={permission.module} />
                    </TableCell>
                    <TableCell>
                      <Stack direction="row" spacing={0.5} useFlexGap flexWrap="wrap">
                        {permission.roles.map((role) => (
                          <Chip key={role.id} size="small" variant="outlined" label={role.title} />
                        ))}
                      </Stack>
                    </TableCell>
                  </TableRow>
                ))}
                {!loading && permissions.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={4} align="center">
                      No permissions match your filters.
                    </TableCell>
                  </TableRow>
                )}
              </TableBody>
            </Table>
          </TableContainer>
        </Card>
      </Stack>
    </DashboardContent>
  );
}
