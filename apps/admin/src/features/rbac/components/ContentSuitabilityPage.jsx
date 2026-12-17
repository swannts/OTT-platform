'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { FormProvider, useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import {
  DndContext,
  closestCenter,
  KeyboardSensor,
  PointerSensor,
  useSensor,
  useSensors,
} from '@dnd-kit/core';
import {
  arrayMove,
  SortableContext,
  sortableKeyboardCoordinates,
  useSortable,
  verticalListSortingStrategy,
} from '@dnd-kit/sortable';
import { CSS } from '@dnd-kit/utilities';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import Divider from '@mui/material/Divider';
import Grid from '@mui/material/Unstable_Grid2';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';
import { Form, Field } from 'src/components/hook-form';
import { Iconify } from 'src/components/iconify';
import { StatusChip, ActionButton } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  createContentSuitabilityCriterion,
  fetchSuitabilityCriteria,
  updateContentSuitabilityCriterion,
} from 'src/store/slices/rbacSlice';
import { RbacPageHeader } from './RbacPageHeader';

const initialForm = { code: '', label: '', label_bn: '', guidance: '', sort_order: 90, reason: '' };

const CriterionSchema = zod.object({
  code: zod.string().trim().min(1, 'Stable code is required.'),
  label: zod.string().trim().min(1, 'Label (English) is required.'),
  label_bn: zod.string().optional().default(''),
  guidance: zod.string().optional().default(''),
  sort_order: zod.coerce.number().default(90),
  reason: zod.string().trim().min(8, 'Reason must be at least 8 characters.').max(500),
});

export function ContentSuitabilityPage() {
  const { user } = useAuthContext();
  const dispatch = useAppDispatch();
  const {
    data: criteriaResponse,
    error: criteriaError,
  } = useAppSelector((state) => state.rbac.suitabilityCriteria);
  const rows = criteriaResponse?.data || [];
  const [orderedRows, setOrderedRows] = useState(rows);
  const [orderDirty, setOrderDirty] = useState(false);
  const [orderReason, setOrderReason] = useState('');
  const [showDisabled, setShowDisabled] = useState(true);
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [busy, setBusy] = useState(false);

  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 5 } }),
    useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates })
  );

  useEffect(() => {
    setOrderedRows(rows);
    setOrderDirty(false);
  }, [rows]);

  const handleDragEnd = ({ active, over }) => {
    if (!over || active.id === over.id) return;
    setOrderedRows((prev) => {
      const oldIndex = prev.findIndex((item) => item.id === active.id);
      const newIndex = prev.findIndex((item) => item.id === over.id);
      if (oldIndex === -1 || newIndex === -1) return prev;
      return arrayMove(prev, oldIndex, newIndex);
    });
    setOrderDirty(true);
  };

  const handleSaveOrder = () =>
    save(async () => {
      const reasonText = orderReason.trim();
      for (let i = 0; i < orderedRows.length; i += 1) {
        const item = orderedRows[i];
        const nextOrder = i + 1;
        if (Number(item.sort_order) !== nextOrder) {
          await dispatch(
            updateContentSuitabilityCriterion({
              id: item.id,
              data: {
                label: item.label,
                label_bn: item.label_bn || null,
                guidance: item.guidance || null,
                sort_order: nextOrder,
                enabled: item.enabled,
                reason: reasonText,
              },
            })
          ).unwrap();
        }
      }
      setOrderReason('');
      setOrderDirty(false);
    });

  const createMethods = useForm({ resolver: zodResolver(CriterionSchema), defaultValues: initialForm });
  const filterMethods = useForm({ defaultValues: { show_disabled: true } });
  const watchedReason = createMethods.watch('reason');

  const load = useCallback(
    () => dispatch(fetchSuitabilityCriteria({ include_disabled: showDisabled })),
    [dispatch, showDisabled]
  );

  useEffect(() => { load(); }, [load]);

  const save = async (operation) => {
    setBusy(true); setError(''); setMessage('');
    try { await operation(); await load(); setMessage('Checklist configuration saved and audited.'); }
    catch (saveError) { setError(typeof saveError === 'string' ? saveError : saveError?.message || 'Checklist change could not be saved.'); }
    finally { setBusy(false); }
  };

  const createCriterion = createMethods.handleSubmit((formData) =>
    save(async () => {
      const { reason: changeReason, ...criterion } = formData;
      await dispatch(createContentSuitabilityCriterion({ ...criterion, sort_order: Number(criterion.sort_order), reason: changeReason })).unwrap();
      createMethods.reset(initialForm);
    })
  );

  const displayError = error || criteriaError;

  return (
    <DashboardContent>
      <RbacPageHeader title="Editorial suitability checklist" description="Configure editorial observation criteria used during content review. These observations do not assign legal age classifications." />
      <Stack spacing={2}>
        {displayError && <Alert severity="error">{displayError}</Alert>}
        {message && <Alert severity="success">{message}</Alert>}
        <Alert severity="info">Disable retired criteria instead of deleting them. A criteria change invalidates saved assessments on pending submissions, which reviewers must complete again.</Alert>
        <Card sx={{ p: 3 }}>
          <Form methods={createMethods} onSubmit={createCriterion}>
            <Stack spacing={2.5}>
              <Box>
                <Typography variant="h6">Add criterion</Typography>
                <Typography variant="body2" color="text.secondary" sx={{ mt: 0.25 }}>
                  Define an editorial observation criterion with English/Bangla labels and reviewer guidance.
                </Typography>
              </Box>

              <Grid container spacing={2}>
                <Grid xs={12} md={3}>
                  <Field.Text
                    name="code"
                    size="small"
                    required
                    label="Stable code"
                    placeholder="e.g. family_values"
                    helperText="Lowercase letters, numbers, underscores"
                  />
                </Grid>
                <Grid xs={12} md={4}>
                  <Field.Text
                    name="label"
                    size="small"
                    required
                    label="Label (English)"
                    placeholder="e.g. Family suitability"
                  />
                </Grid>
                <Grid xs={12} md={3}>
                  <Field.Text
                    name="label_bn"
                    size="small"
                    label="Label (Bangla)"
                    placeholder="Optional Bangla label"
                  />
                </Grid>
                <Grid xs={12} md={2}>
                  <Field.Text
                    name="sort_order"
                    size="small"
                    type="number"
                    label="Display order"
                    helperText="Lower appears first"
                  />
                </Grid>

                <Grid xs={12}>
                  <Field.Text
                    name="guidance"
                    size="small"
                    multiline
                    minRows={2}
                    label="Reviewer guidance"
                    placeholder="Explain what reviewers should observe and document when evaluating this criterion…"
                  />
                </Grid>
              </Grid>

              <Divider />

              <Stack
                direction={{ xs: 'column', md: 'row' }}
                spacing={2}
                alignItems={{ md: 'flex-start' }}
              >
                <Field.Text
                  name="reason"
                  size="small"
                  required
                  label="Reason for configuration change"
                  placeholder="Briefly explain why this criterion is being added (min 8 characters)"
                  helperText="Recorded in the administrative audit log."
                  inputProps={{ minLength: 8, maxLength: 500 }}
                />
                <Button
                  type="submit"
                  variant="contained"
                  color="inherit"
                  disabled={busy || (watchedReason || '').trim().length < 8}
                  startIcon={<Iconify icon="solar:add-circle-linear" width={16} />}
                  sx={{ height: 40, px: 2.5, flexShrink: 0 }}
                >
                  Add criterion
                </Button>
              </Stack>
            </Stack>
          </Form>
        </Card>
        <Card>
          <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ px: 2.5, py: 2 }}>
            <Typography variant="h6">Configured criteria</Typography>
            <Form methods={filterMethods} onSubmit={(event) => event.preventDefault()}>
              <Field.Switch
                name="show_disabled"
                label="Show disabled"
                slotProps={{
                  switch: {
                    onChange: (event) => {
                      filterMethods.setValue('show_disabled', event.target.checked);
                      setShowDisabled(event.target.checked);
                    },
                  },
                }}
              />
            </Form>
          </Stack>
          {orderDirty && (
            <Stack
              direction={{ xs: 'column', sm: 'row' }}
              spacing={1.5}
              alignItems={{ sm: 'center' }}
              justifyContent="space-between"
              sx={{ px: 2.5, py: 1.5, bgcolor: 'action.hover', borderTop: 1, borderColor: 'divider' }}
            >
              <Typography variant="body2" fontWeight={600}>
                Row order changed — enter a reason to save positions.
              </Typography>
              <Stack direction="row" spacing={1} alignItems="center">
                <TextField
                  size="small"
                  label="Order change reason"
                  placeholder="Min 8 chars..."
                  value={orderReason}
                  onChange={(e) => setOrderReason(e.target.value)}
                  sx={{ minWidth: 220, bgcolor: 'background.paper', borderRadius: 1 }}
                />
                <Button
                  size="small"
                  variant="contained"
                  disabled={busy || orderReason.trim().length < 8}
                  onClick={handleSaveOrder}
                  sx={{ height: 40, px: 2, flexShrink: 0 }}
                >
                  Save order
                </Button>
                <Button
                  size="small"
                  variant="outlined"
                  disabled={busy}
                  onClick={() => {
                    setOrderedRows(rows);
                    setOrderDirty(false);
                    setOrderReason('');
                  }}
                  sx={{ height: 40, flexShrink: 0 }}
                >
                  Reset
                </Button>
              </Stack>
            </Stack>
          )}
          <TableContainer>
            <DndContext sensors={sensors} collisionDetection={closestCenter} onDragEnd={handleDragEnd}>
              <SortableContext items={orderedRows.map((r) => r.id)} strategy={verticalListSortingStrategy}>
                <Table sx={{ '& td': { verticalAlign: 'top', py: 2 } }}>
                  <TableHead>
                    <TableRow>
                      <TableCell sx={{ width: 96 }}>Position</TableCell>
                      <TableCell sx={{ minWidth: 260 }}>Criterion</TableCell>
                      <TableCell sx={{ minWidth: 320 }}>Guidance</TableCell>
                      <TableCell sx={{ width: 150 }}>Status</TableCell>
                      <TableCell sx={{ minWidth: 280 }}>Change &amp; Save</TableCell>
                    </TableRow>
                  </TableHead>
                  <TableBody>
                    {orderedRows.map((row, index) => (
                      <CriterionRow
                        key={row.id}
                        row={row}
                        position={index + 1}
                        busy={busy}
                        onSave={(changes, why) =>
                          save(() =>
                            dispatch(
                              updateContentSuitabilityCriterion({ id: row.id, data: { ...changes, reason: why } })
                            ).unwrap()
                          )
                        }
                      />
                    ))}
                    {!orderedRows.length && (
                      <TableRow>
                        <TableCell colSpan={5} align="center">
                          No criteria found.
                        </TableCell>
                      </TableRow>
                    )}
                  </TableBody>
                </Table>
              </SortableContext>
            </DndContext>
          </TableContainer>
        </Card>
        <Typography variant="caption" color="text.secondary">Signed in as {user?.name || user?.email || 'authorized staff'}. Criteria edits require a reason and are recorded in the audit log.</Typography>
      </Stack>
    </DashboardContent>
  );
}

function CriterionRow({ row, position, busy, onSave }) {
  const {
    attributes,
    listeners,
    setNodeRef,
    setActivatorNodeRef,
    transform,
    transition,
    isDragging,
  } = useSortable({ id: row.id });

  const rowMethods = useForm({
    defaultValues: {
      label: row.label,
      label_bn: row.label_bn || '',
      guidance: row.guidance || '',
      sort_order: position,
      enabled: row.enabled,
      reason: '',
    },
  });

  useEffect(() => {
    rowMethods.reset({
      label: row.label,
      label_bn: row.label_bn || '',
      guidance: row.guidance || '',
      sort_order: position,
      enabled: row.enabled,
      reason: '',
    });
  }, [row, position, rowMethods]);

  const watchedEnabled = rowMethods.watch('enabled');
  const watchedRowReason = rowMethods.watch('reason');

  const handleSave = rowMethods.handleSubmit((values) =>
    onSave(
      {
        label: values.label,
        label_bn: values.label_bn || null,
        guidance: values.guidance || null,
        sort_order: position,
        enabled: values.enabled,
      },
      values.reason.trim()
    )
  );

  return (
    <FormProvider {...rowMethods}>
      <TableRow
        ref={setNodeRef}
        hover
        style={{
          transform: CSS.Transform.toString(transform),
          transition,
          opacity: isDragging ? 0.65 : 1,
          backgroundColor: isDragging ? 'rgba(0, 167, 111, 0.06)' : undefined,
        }}
      >
        <TableCell sx={{ width: 96 }}>
          <Stack direction="row" alignItems="center" spacing={1} sx={{ pt: 0.75 }}>
            <Box
              ref={setActivatorNodeRef}
              {...attributes}
              {...listeners}
              role="button"
              aria-label={`Drag to reorder ${row.label}`}
              sx={{
                display: 'inline-flex',
                alignItems: 'center',
                justifyContent: 'center',
                width: 28,
                height: 28,
                borderRadius: 1,
                color: 'text.secondary',
                cursor: isDragging ? 'grabbing' : 'grab',
                '&:hover': { bgcolor: 'action.hover', color: 'text.primary' },
              }}
            >
              <Iconify icon="mdi:drag" width={18} />
            </Box>
            <Chip size="small" label={`#${position}`} variant="outlined" sx={{ fontWeight: 700 }} />
          </Stack>
        </TableCell>
        <TableCell sx={{ minWidth: 260 }}>
          <Stack spacing={1.25}>
            <Typography
              variant="caption"
              sx={{
                fontFamily: 'monospace',
                fontWeight: 600,
                color: 'text.secondary',
                bgcolor: 'action.hover',
                px: 1,
                py: 0.25,
                borderRadius: 1,
                width: 'fit-content',
              }}
            >
              {row.code}
            </Typography>
            <Field.Text name="label" size="small" label="Label (English)" />
            <Field.Text name="label_bn" size="small" label="Label (Bangla)" />
          </Stack>
        </TableCell>
        <TableCell sx={{ minWidth: 320 }}>
          <Field.Text name="guidance" size="small" label="Guidance" multiline minRows={2} maxRows={4} />
        </TableCell>
        <TableCell sx={{ width: 150 }}>
          <Stack direction="row" alignItems="center" spacing={1} sx={{ pt: 0.75 }}>
            <StatusChip status={watchedEnabled ? 'active' : 'disabled'} />
            <Field.Switch
              name="enabled"
              label=""
              sx={{ m: 0, '& .MuiFormControlLabel-label': { display: 'none' } }}
              slotProps={{ switch: { size: 'small', inputProps: { 'aria-label': `Enable ${row.label}` } } }}
            />
          </Stack>
        </TableCell>
        <TableCell sx={{ minWidth: 280 }}>
          <Stack direction="row" spacing={1} alignItems="center">
            <Field.Text
              name="reason"
              size="small"
              label="Change reason"
              placeholder="Min 8 chars..."
            />
            <ActionButton
              action="update"
              size="small"
              variant="contained"
              disabled={busy || (watchedRowReason || '').trim().length < 8}
              onClick={handleSave}
              sx={{ height: 40, px: 2, flexShrink: 0 }}
            >
              Save
            </ActionButton>
          </Stack>
        </TableCell>
      </TableRow>
    </FormProvider>
  );
}
