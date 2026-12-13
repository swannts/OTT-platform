'use client';

import { z as zod } from 'zod';
import { useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';

import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import Divider from '@mui/material/Divider';
import Grid from '@mui/material/Grid';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { Iconify } from 'src/components/iconify';
import { StatusChip, ActionButton } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  createContentRightsContract,
  deactivateContentRightsContract,
  fetchContentLicenses,
  fetchContentLicenseWindow,
  fetchItemContentRightsContracts,
  replaceContentRightsContract,
  updateContentLicenseWindow,
  uploadContentRightsDocument,
} from 'src/store/slices/rbacSlice';

import { PERMISSIONS, hasPermission } from '../permissions';
import { RbacPageHeader } from './RbacPageHeader';

const CONTENT_TYPES = [
  { value: 'entertainment', label: 'Movie or series' },
  { value: 'episode', label: 'Episode' },
  { value: 'video', label: 'Video' },
];

const ContractSchema = zod.object({
  licensor: zod.string().trim().min(1, 'Licensor / rights holder is required.'),
  contract_reference: zod.string().trim().min(1, 'Contract reference is required.'),
  rights_start_date: zod.string().optional().default(''),
  rights_end_date: zod.string().optional().default(''),
  territory_codes: zod.string().trim().min(1, 'Territory codes are required.'),
  notes: zod.string().optional().default(''),
});

const DeactivateSchema = zod.object({
  status: zod.string().min(1),
  reason: zod.string().max(500).optional().default(''),
});

function toUtcInput(value) {
  return value ? new Date(value).toISOString().slice(0, 16) : '';
}

function fromUtcInput(value) {
  if (!value) return null;
  const date = new Date(`${value}:00Z`);
  return Number.isNaN(date.getTime()) ? null : date.toISOString();
}

function normalizeCountryCodes(value) {
  return value
    .split(',')
    .map((code) => code.trim().toUpperCase())
    .filter(Boolean);
}

function firstErrorMessage(error, fallback) {
  if (typeof error === 'string') return error;
  const validationErrors = error?.response?.data?.errors;
  return (
    (validationErrors && Object.values(validationErrors).flat()[0]) ||
    error?.response?.data?.message ||
    error?.message ||
    fallback
  );
}

export function ContentLicensingPage() {
  const { user } = useAuthContext();
  const dispatch = useAppDispatch();
  const { data: expiringRightsResponse } = useAppSelector((state) => state.rbac.contentLicenses);
  const expiringRights = expiringRightsResponse?.data || [];
  const [contentType, setContentType] = useState('entertainment');
  const [contentId, setContentId] = useState('');
  const [baseline, setBaseline] = useState(null);
  const [busyAction, setBusyAction] = useState('');
  const [loadedContentKey, setLoadedContentKey] = useState('');
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [contracts, setContracts] = useState([]);
  const [contractDocument, setContractDocument] = useState(null);
  const [deactivateTarget, setDeactivateTarget] = useState(null);
  const [replaceTarget, setReplaceTarget] = useState(null);

  const lookupMethods = useForm({ defaultValues: { content_type: 'entertainment', content_id: '' } });
  const windowMethods = useForm({ defaultValues: { starts_at: '', ends_at: '', allowed_country_codes: '' } });
  const contractMethods = useForm({
    resolver: zodResolver(ContractSchema),
    defaultValues: { licensor: '', contract_reference: '', rights_start_date: '', rights_end_date: '', territory_codes: '', notes: '' },
  });
  const deactivateMethods = useForm({
    resolver: zodResolver(DeactivateSchema),
    defaultValues: { status: 'inactive', reason: '' },
  });
  const replaceMethods = useForm({
    resolver: zodResolver(ContractSchema),
    defaultValues: { licensor: '', contract_reference: '', rights_start_date: '', rights_end_date: '', territory_codes: '', notes: '' },
  });

  const startsAt = windowMethods.watch('starts_at');
  const endsAt = windowMethods.watch('ends_at');
  const allowedCountryCodes = windowMethods.watch('allowed_country_codes');
  const contractLicensor = contractMethods.watch('licensor');
  const contractReference = contractMethods.watch('contract_reference');
  const contractTerritories = contractMethods.watch('territory_codes');
  const replaceLicensor = replaceMethods.watch('licensor');
  const replaceReference = replaceMethods.watch('contract_reference');
  const replaceTerritories = replaceMethods.watch('territory_codes');

  const canSchedule = hasPermission(user, PERMISSIONS.CONTENT_SCHEDULE);
  const currentContentKey = `${contentType}:${contentId.trim()}`;
  const isLoaded = Boolean(contentId.trim()) && loadedContentKey === currentContentKey;
  const hasSchedule = Boolean(startsAt || endsAt);
  const isDirty = baseline
    ? JSON.stringify({ startsAt, endsAt, allowedCountryCodes }) !== JSON.stringify(baseline)
    : false;

  useEffect(() => {
    dispatch(fetchContentLicenses({ expiring_days: 90, per_page: 100 }));
  }, [dispatch]);

  const resetLoadedWindow = () => {
    windowMethods.reset({ starts_at: '', ends_at: '', allowed_country_codes: '' });
    setBaseline(null);
    setLoadedContentKey('');
    setError('');
    setMessage('');
  };

  const loadWindow = lookupMethods.handleSubmit(async (formData) => {
    const requestedType = formData.content_type;
    const requestedId = (formData.content_id || '').trim();
    if (!requestedId) return;

    setBusyAction('load');
    setError('');
    setMessage('');
    setLoadedContentKey('');
    try {
      const response = await dispatch(fetchContentLicenseWindow({ type: requestedType, id: requestedId })).unwrap();
      const nextWindow = {
        startsAt: toUtcInput(response.data?.starts_at),
        endsAt: toUtcInput(response.data?.ends_at),
        allowedCountryCodes: (response.data?.allowed_country_codes || []).join(', '),
      };
      windowMethods.reset({
        starts_at: nextWindow.startsAt,
        ends_at: nextWindow.endsAt,
        allowed_country_codes: nextWindow.allowedCountryCodes,
      });
      setBaseline(nextWindow);
      setLoadedContentKey(`${requestedType}:${requestedId}`);
      const rights = await dispatch(fetchItemContentRightsContracts({ content_type: requestedType, content_id: requestedId, per_page: 100 })).unwrap();
      setContracts(rights.data || []);
      setMessage('Licensing settings loaded for this catalog item.');
    } catch (loadError) {
      resetLoadedWindow();
      setError(firstErrorMessage(loadError, 'The licensing settings could not be loaded.'));
    } finally {
      setBusyAction('');
    }
  });

  const saveWindow = windowMethods.handleSubmit(async (formData) => {
    const startsAtUtc = fromUtcInput(formData.starts_at);
    const endsAtUtc = fromUtcInput(formData.ends_at);
    const countryCodes = normalizeCountryCodes(formData.allowed_country_codes || '');

    if ((formData.starts_at && !startsAtUtc) || (formData.ends_at && !endsAtUtc)) {
      setError('Enter valid start and end dates, or leave a date blank for an open boundary.');
      return;
    }
    if (startsAtUtc && endsAtUtc && new Date(endsAtUtc) <= new Date(startsAtUtc)) {
      setError('The end date must be later than the start date.');
      return;
    }
    if (countryCodes.some((code) => !/^[A-Z]{2}$/.test(code))) {
      setError('Use two-letter ISO country codes separated by commas, such as BD, MY, ID.');
      return;
    }
    if (new Set(countryCodes).size !== countryCodes.length) {
      setError('Remove duplicate country codes before saving.');
      return;
    }

    setBusyAction('save');
    setError('');
    setMessage('');
    try {
      const response = await dispatch(updateContentLicenseWindow({
        type: contentType,
        id: contentId.trim(),
        data: {
          starts_at: startsAtUtc,
          ends_at: endsAtUtc,
          allowed_country_codes: countryCodes,
        },
      })).unwrap();
      const savedWindow = {
        startsAt: toUtcInput(response.data?.starts_at),
        endsAt: toUtcInput(response.data?.ends_at),
        allowedCountryCodes: (response.data?.allowed_country_codes || []).join(', '),
      };
      windowMethods.reset({
        starts_at: savedWindow.startsAt,
        ends_at: savedWindow.endsAt,
        allowed_country_codes: savedWindow.allowedCountryCodes,
      });
      setBaseline(savedWindow);
      setMessage(
        'Licensing settings saved. Playback availability updates using UTC dates and the configured country allowlist.'
      );
    } catch (saveError) {
      setError(firstErrorMessage(saveError, 'The licensing settings could not be saved.'));
    } finally {
      setBusyAction('');
    }
  });

  const clearSchedule = async () => {
    setBusyAction('clear');
    setError('');
    setMessage('');
    try {
      await dispatch(updateContentLicenseWindow({
        type: contentType,
        id: contentId.trim(),
        data: {
          starts_at: null,
          ends_at: null,
        },
      })).unwrap();
      const clearedSchedule = { ...baseline, startsAt: '', endsAt: '' };
      windowMethods.setValue('starts_at', '');
      windowMethods.setValue('ends_at', '');
      setBaseline(clearedSchedule);
      setMessage('The date schedule was cleared. The country allowlist remains in effect.');
    } catch (clearError) {
      setError(firstErrorMessage(clearError, 'The schedule could not be cleared.'));
    } finally {
      setBusyAction('');
    }
  };

  const saveRightsContract = contractMethods.handleSubmit(async (formData) => {
    if (!isLoaded) return;
    setBusyAction('contract'); setError(''); setMessage('');
    try {
      const payload = {
        content_type: contentType, content_id: contentId.trim(), licensor: formData.licensor.trim(),
        contract_reference: formData.contract_reference.trim(), rights_start_date: formData.rights_start_date || null,
        rights_end_date: formData.rights_end_date || null,
        territory_codes: normalizeCountryCodes(formData.territory_codes), notes: formData.notes || null,
      };
      const created = await dispatch(createContentRightsContract(payload)).unwrap();
      const selectedDocument = contractDocument;
      contractMethods.reset({ licensor: '', contract_reference: '', rights_start_date: '', rights_end_date: '', territory_codes: '', notes: '' });
      setContractDocument(null);
      if (selectedDocument) await dispatch(uploadContentRightsDocument({ id: created.data.id, file: selectedDocument })).unwrap();
      const [result] = await Promise.all([
        dispatch(fetchItemContentRightsContracts({ content_type: contentType, content_id: contentId.trim(), per_page: 100 })).unwrap(),
        dispatch(fetchContentLicenses({ expiring_days: 90, per_page: 100 })),
      ]);
      setContracts(result.data || []);
      setMessage('Acquisition contract recorded. Territory/date conflicts are checked before saving.');
    } catch (contractError) {
      const latest = await dispatch(fetchItemContentRightsContracts({ content_type: contentType, content_id: contentId.trim(), per_page: 100 })).unwrap().catch(() => null);
      if (latest) setContracts(latest.data || []);
      setError(firstErrorMessage(contractError, 'The rights contract could not be saved.'));
    } finally { setBusyAction(''); }
  });

  const deactivateContract = deactivateMethods.handleSubmit(async (formData) => {
    if (!deactivateTarget) return;
    setBusyAction('deactivate');
    setError('');
    setMessage('');
    try {
      await dispatch(deactivateContentRightsContract({
        id: deactivateTarget.id,
        data: {
          status: formData.status,
          reason: (formData.reason || '').trim() || null,
        },
      })).unwrap();
      const [rights] = await Promise.all([
        dispatch(fetchItemContentRightsContracts({ content_type: contentType, content_id: contentId.trim(), per_page: 100 })).unwrap(),
        dispatch(fetchContentLicenses({ expiring_days: 90, per_page: 100 })),
      ]);
      setContracts(rights.data || []);
      setDeactivateTarget(null);
      setMessage('Rights contract deactivated.');
    } catch (actionError) {
      setError(firstErrorMessage(actionError, 'Could not deactivate rights contract.'));
    } finally {
      setBusyAction('');
    }
  });

  const replaceContract = replaceMethods.handleSubmit(async (formData) => {
    if (!replaceTarget) return;
    setBusyAction('replace');
    setError('');
    setMessage('');
    try {
      await dispatch(replaceContentRightsContract({
        id: replaceTarget.id,
        data: {
          content_type: contentType,
          content_id: contentId.trim(),
          licensor: formData.licensor.trim(),
          contract_reference: formData.contract_reference.trim(),
          rights_start_date: formData.rights_start_date || null,
          rights_end_date: formData.rights_end_date || null,
          territory_codes: normalizeCountryCodes(formData.territory_codes),
          notes: (formData.notes || '').trim() || null,
        },
      })).unwrap();
      const [rights] = await Promise.all([
        dispatch(fetchItemContentRightsContracts({ content_type: contentType, content_id: contentId.trim(), per_page: 100 })).unwrap(),
        dispatch(fetchContentLicenses({ expiring_days: 90, per_page: 100 })),
      ]);
      setContracts(rights.data || []);
      setReplaceTarget(null);
      setMessage('Rights contract replaced.');
    } catch (actionError) {
      setError(firstErrorMessage(actionError, 'Could not replace rights contract.'));
    } finally {
      setBusyAction('');
    }
  });

  return (
    <DashboardContent>
      <RbacPageHeader
        title="Content licensing"
        description="Control when and where catalog items can play. Episode playback also honors its parent series restrictions."
      />

      <Stack spacing={2.5}>
        {expiringRights.length > 0 && <Alert severity="warning"><Typography fontWeight={650}>Rights expiry watch · {expiringRights.length} contract{expiringRights.length === 1 ? '' : 's'} expire within 90 days</Typography><Typography variant="body2" sx={{ mt: 0.5 }}>{expiringRights.slice(0, 5).map((contract) => `${contract.contract_reference} (${contract.content_type} ${contract.content_id}) · ${contract.rights_end_date}`).join('  |  ')}{expiringRights.length > 5 ? `  ·  and ${expiringRights.length - 5} more` : ''}</Typography></Alert>}
        {error && (
          <Alert severity="error" onClose={() => setError('')}>
            {error}
          </Alert>
        )}
        {message && (
          <Alert severity="success" onClose={() => setMessage('')}>
            {message}
          </Alert>
        )}
        {!canSchedule && (
          <Alert severity="info">
            You can view licensing settings. The content scheduling permission is required to change
            them.
          </Alert>
        )}

        <Card
          sx={{ border: 1, borderColor: 'divider', boxShadow: '0 8px 24px rgba(15, 23, 42, 0.04)' }}
        >
          <CardContent sx={{ p: { xs: 2, sm: 3 }, '&:last-child': { pb: { xs: 2, sm: 3 } } }}>
            <Stack spacing={3}>
              <Box>
                <Typography variant="h6">Find a catalog item</Typography>
                <Typography variant="body2" color="text.secondary" sx={{ mt: 0.5 }}>
                  Load an item first to view or update its playback rules.
                </Typography>
              </Box>

              <Form methods={lookupMethods} onSubmit={loadWindow}>
                <Grid container spacing={1.5} alignItems="flex-start">
                  <Grid item xs={12} sm={5} md={4}>
                    <Field.Select
                      name="content_type"
                      label="Content type"
                      onChange={(event) => {
                        lookupMethods.setValue('content_type', event.target.value);
                        lookupMethods.setValue('content_id', '');
                        setContentType(event.target.value);
                        setContentId('');
                        resetLoadedWindow();
                      }}
                      disabled={Boolean(busyAction)}
                    >
                      {CONTENT_TYPES.map((type) => (
                        <MenuItem key={type.value} value={type.value}>
                          {type.label}
                        </MenuItem>
                      ))}
                    </Field.Select>
                  </Grid>
                  <Grid item xs={12} sm={5} md={6}>
                    <Field.Text
                      name="content_id"
                      required
                      label="Content ID"
                      placeholder="Paste the movie, episode, or video ID"
                      onChange={(event) => {
                        lookupMethods.setValue('content_id', event.target.value);
                        setContentId(event.target.value);
                        resetLoadedWindow();
                      }}
                      inputProps={{ maxLength: 64 }}
                      disabled={Boolean(busyAction)}
                    />
                  </Grid>
                  <Grid item xs={12} sm={2}>
                    <Button
                      type="submit"
                      fullWidth
                      variant="outlined"
                      startIcon={
                        <Iconify
                          icon={
                            busyAction === 'load' ? 'solar:refresh-bold' : 'solar:magnifer-bold'
                          }
                        />
                      }
                      disabled={Boolean(busyAction) || !contentId.trim()}
                      sx={{ minHeight: 56, whiteSpace: 'nowrap' }}
                    >
                      {busyAction === 'load' ? 'Loading…' : 'Load settings'}
                    </Button>
                  </Grid>
                </Grid>
              </Form>

              {isLoaded && (
                <Stack direction="row" alignItems="center" spacing={1} useFlexGap flexWrap="wrap">
                  <Chip
                    icon={<Iconify icon="solar:check-circle-bold" />}
                    color="success"
                    variant="soft"
                    label="Item loaded"
                  />
                  <Typography variant="body2" color="text.secondary">
                    {CONTENT_TYPES.find((type) => type.value === contentType)?.label} · ID{' '}
                    {contentId.trim()}
                  </Typography>
                </Stack>
              )}

              <Divider />

              <Form methods={windowMethods} onSubmit={saveWindow}>
                <Stack spacing={3}>
                  <Box>
                    <Stack
                      direction={{ xs: 'column', sm: 'row' }}
                      justifyContent="space-between"
                      alignItems={{ sm: 'center' }}
                      spacing={0.5}
                      sx={{ mb: 2 }}
                    >
                      <Box>
                        <Typography variant="subtitle1" sx={{ fontWeight: 650 }}>
                          Playback schedule
                        </Typography>
                        <Typography variant="body2" color="text.secondary">
                          Leave a boundary blank to keep it open.
                        </Typography>
                      </Box>
                      <Chip
                        size="small"
                        variant="outlined"
                        icon={<Iconify icon="solar:clock-circle-bold" />}
                        label="All times UTC"
                      />
                    </Stack>
                    <Grid container spacing={1.5}>
                      <Grid item xs={12} md={6}>
                        <Field.DateTimePicker
                          name="starts_at"
                          label="Starts at"
                          valueFormat="YYYY-MM-DDTHH:mm"
                          disabled={!isLoaded || !canSchedule || Boolean(busyAction)}
                          slotProps={{ textField: { helperText: 'Blank means playback is already available.' } }}
                        />
                      </Grid>
                      <Grid item xs={12} md={6}>
                        <Field.DateTimePicker
                          name="ends_at"
                          label="Ends at"
                          valueFormat="YYYY-MM-DDTHH:mm"
                          disabled={!isLoaded || !canSchedule || Boolean(busyAction)}
                          slotProps={{ textField: { helperText: 'Blank means playback does not expire.' } }}
                        />
                      </Grid>
                    </Grid>
                  </Box>

                  <Box>
                    <Typography variant="subtitle1" sx={{ fontWeight: 650, mb: 0.5 }}>
                      Territory allowlist
                    </Typography>
                    <Typography variant="body2" color="text.secondary" sx={{ mb: 1.5 }}>
                      Playback is allowed only in the listed countries. Leave empty to allow all
                      territories.
                    </Typography>
                    <Field.Text
                      name="allowed_country_codes"
                      label="ISO country codes"
                      placeholder="BD, MY, ID"
                      helperText="Enter two-letter country codes separated by commas. A trusted edge country signal is required for restricted content."
                      disabled={!isLoaded || !canSchedule || Boolean(busyAction)}
                    />
                  </Box>

                  {canSchedule && (
                    <>
                      <Divider />
                      <Stack
                        direction={{ xs: 'column-reverse', sm: 'row' }}
                        justifyContent="space-between"
                        alignItems={{ sm: 'center' }}
                        spacing={1.5}
                      >
                        <Typography variant="caption" color="text.secondary">
                          Changes apply to playback checks after they are saved.
                        </Typography>
                        <Stack direction="row" spacing={1} justifyContent="flex-end">
                          <Button
                            type="button"
                            color="inherit"
                            onClick={clearSchedule}
                            disabled={Boolean(busyAction) || !isLoaded || !hasSchedule}
                          >
                            Clear dates
                          </Button>
                          <Button
                            type="submit"
                            variant="contained"
                            disabled={Boolean(busyAction) || !isLoaded || !isDirty}
                            startIcon={
                              <Iconify
                                icon={
                                  busyAction === 'save' ? 'solar:refresh-bold' : 'solar:diskette-bold'
                                }
                              />
                            }
                          >
                            {busyAction === 'save' ? 'Saving…' : 'Save licensing'}
                          </Button>
                        </Stack>
                      </Stack>
                    </>
                  )}
                </Stack>
              </Form>
            </Stack>
          </CardContent>
        </Card>
        <Card sx={{ border: 1, borderColor: 'divider', boxShadow: '0 8px 24px rgba(15, 23, 42, 0.04)' }}>
          <CardContent><Stack spacing={2}>
            <Box><Typography variant="h6">Acquisition and contract records</Typography><Typography variant="body2" color="text.secondary">Attach licensing evidence to this catalog item. Conflicting active territory and date windows are rejected.</Typography></Box>
            {!isLoaded ? <Alert severity="info">Load a catalog item above to manage its acquisition rights.</Alert> : <>
              {contracts.map((contract) => <Card variant="outlined" key={contract.id}><CardContent><Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1}>
                <Box>
                  <Stack direction="row" spacing={1} alignItems="center" useFlexGap flexWrap="wrap">
                    <Typography fontWeight={600}>{contract.licensor} · {contract.contract_reference}</Typography>
                    <StatusChip status={contract.status || 'active'} />
                  </Stack>
                  <Typography variant="body2" color="text.secondary">{contract.rights_start_date || 'Open start'} – {contract.rights_end_date || 'No expiry'} · {contract.territory_codes.join(', ')}</Typography>
                  <Typography variant="caption" color="text.secondary">{contract.document_attached ? 'Contract document attached' : 'No document attached'}</Typography>
                </Box>
                <Stack direction="row" spacing={0.5} flexWrap="wrap" useFlexGap>
                  {contract.document_attached && <ActionButton action="open" onClick={() => window.open(`/api/admin/content-rights/contracts/${contract.id}/document`, '_blank', 'noopener,noreferrer')}>Open contract</ActionButton>}
                  {canSchedule && contract.status === 'active' && (
                    <>
                      <ActionButton action="update" disabled={Boolean(busyAction)} onClick={() => {
                        setReplaceTarget(contract);
                        replaceMethods.reset({
                          licensor: contract.licensor || '',
                          contract_reference: '',
                          rights_start_date: contract.rights_start_date || '',
                          rights_end_date: contract.rights_end_date || '',
                          territory_codes: (contract.territory_codes || []).join(', '),
                          notes: contract.notes || '',
                        });
                      }}>Replace</ActionButton>
                      <ActionButton action="disable" disabled={Boolean(busyAction)} onClick={() => {
                        setDeactivateTarget(contract);
                        deactivateMethods.reset({ status: 'inactive', reason: '' });
                      }}>Deactivate</ActionButton>
                    </>
                  )}
                </Stack>
              </Stack></CardContent></Card>)}
              {contracts.length === 0 && <Typography variant="body2" color="text.secondary">No acquisition contracts recorded for this item.</Typography>}
              {canSchedule && <><Divider /><Typography variant="subtitle1" fontWeight={650}>Add rights record</Typography><Form methods={contractMethods} onSubmit={saveRightsContract}><Grid container spacing={1.5}>
                <Grid item xs={12} md={6}><Field.Text name="licensor" required label="Licensor / rights holder" /></Grid>
                <Grid item xs={12} md={6}><Field.Text name="contract_reference" required label="Contract reference" /></Grid>
                <Grid item xs={12} md={6}><Field.DatePicker name="rights_start_date" label="Rights start" valueFormat="YYYY-MM-DD" /></Grid>
                <Grid item xs={12} md={6}><Field.DatePicker name="rights_end_date" label="Rights end / expiry" valueFormat="YYYY-MM-DD" /></Grid>
                <Grid item xs={12}><Field.Text name="territory_codes" required label="Territory codes" placeholder="BD, MY, ID" helperText="ISO alpha-2 country codes. Overlapping active contracts for the same title are blocked." /></Grid>
                <Grid item xs={12}><Field.Text name="notes" multiline minRows={2} label="Internal rights notes" /></Grid>
                <Grid item xs={12}><Button component="label" variant="outlined">{contractDocument?.name || 'Attach contract (PDF, DOC, DOCX · max 25 MB)'}<input hidden type="file" accept=".pdf,.doc,.docx" onChange={(event) => setContractDocument(event.target.files?.[0] || null)} /></Button></Grid>
                <Grid item xs={12}><Button type="submit" variant="contained" disabled={busyAction === 'contract' || !contractLicensor?.trim() || !contractReference?.trim() || !contractTerritories?.trim()}>{busyAction === 'contract' ? 'Saving…' : 'Save acquisition record'}</Button></Grid>
              </Grid></Form></>}
            </>}
          </Stack></CardContent>
        </Card>
      </Stack>

      <Dialog open={Boolean(deactivateTarget)} onClose={() => !busyAction && setDeactivateTarget(null)} fullWidth maxWidth="xs">
        <Form methods={deactivateMethods} onSubmit={deactivateContract}>
          <DialogTitle>Deactivate rights contract</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                Deactivate <strong>{deactivateTarget?.licensor} · {deactivateTarget?.contract_reference}</strong>.
              </Typography>
              <Field.Select name="status" label="Target status">
                <MenuItem value="inactive">Inactive</MenuItem>
                <MenuItem value="terminated">Terminated</MenuItem>
              </Field.Select>
              <Field.Text
                name="reason"
                multiline
                minRows={2}
                label="Reason (optional)"
                inputProps={{ maxLength: 500 }}
              />
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setDeactivateTarget(null)} disabled={Boolean(busyAction)}>Cancel</Button>
            <Button type="submit" color="error" variant="contained" disabled={Boolean(busyAction)}>
              {busyAction === 'deactivate' ? 'Deactivating…' : 'Deactivate contract'}
            </Button>
          </DialogActions>
        </Form>
      </Dialog>

      <Dialog open={Boolean(replaceTarget)} onClose={() => !busyAction && setReplaceTarget(null)} fullWidth maxWidth="sm">
        <Form methods={replaceMethods} onSubmit={replaceContract}>
          <DialogTitle>Replace rights contract</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                Replacing <strong>{replaceTarget?.licensor} · {replaceTarget?.contract_reference}</strong> will mark it inactive and create a new active contract.
              </Typography>
              <Grid container spacing={1.5}>
                <Grid item xs={12} md={6}><Field.Text name="licensor" required label="Licensor / rights holder" /></Grid>
                <Grid item xs={12} md={6}><Field.Text name="contract_reference" required label="New contract reference" /></Grid>
                <Grid item xs={12} md={6}><Field.DatePicker name="rights_start_date" label="Rights start" valueFormat="YYYY-MM-DD" /></Grid>
                <Grid item xs={12} md={6}><Field.DatePicker name="rights_end_date" label="Rights end / expiry" valueFormat="YYYY-MM-DD" /></Grid>
                <Grid item xs={12}><Field.Text name="territory_codes" required label="Territory codes" placeholder="BD, MY, ID" /></Grid>
                <Grid item xs={12}><Field.Text name="notes" multiline minRows={2} label="Internal rights notes" /></Grid>
              </Grid>
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setReplaceTarget(null)} disabled={Boolean(busyAction)}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={Boolean(busyAction) || !replaceLicensor?.trim() || !replaceReference?.trim() || !replaceTerritories?.trim()}>
              {busyAction === 'replace' ? 'Replacing…' : 'Replace contract'}
            </Button>
          </DialogActions>
        </Form>
      </Dialog>
    </DashboardContent>
  );
}
