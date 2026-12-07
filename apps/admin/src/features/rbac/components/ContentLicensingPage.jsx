'use client';

import { useEffect, useState } from 'react';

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
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';

import { Iconify } from 'src/components/iconify';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';

import { hasPermission } from '../permissions';
import { rbacApi } from '../api/rbac.api';
import { RbacPageHeader } from './RbacPageHeader';

const CONTENT_TYPES = [
  { value: 'entertainment', label: 'Movie or series' },
  { value: 'episode', label: 'Episode' },
  { value: 'video', label: 'Video' },
];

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
  const validationErrors = error.response?.data?.errors;
  return (
    (validationErrors && Object.values(validationErrors).flat()[0]) ||
    error.response?.data?.message ||
    fallback
  );
}

export function ContentLicensingPage() {
  const { user } = useAuthContext();
  const [contentType, setContentType] = useState('entertainment');
  const [contentId, setContentId] = useState('');
  const [startsAt, setStartsAt] = useState('');
  const [endsAt, setEndsAt] = useState('');
  const [allowedCountryCodes, setAllowedCountryCodes] = useState('');
  const [baseline, setBaseline] = useState(null);
  const [busyAction, setBusyAction] = useState('');
  const [loadedContentKey, setLoadedContentKey] = useState('');
  const [error, setError] = useState('');
  const [message, setMessage] = useState('');
  const [contracts, setContracts] = useState([]);
  const [contractForm, setContractForm] = useState({ licensor: '', contract_reference: '', rights_start_date: '', rights_end_date: '', territory_codes: '', notes: '' });
  const [contractDocument, setContractDocument] = useState(null);
  const [expiringRights, setExpiringRights] = useState([]);
  const [deactivateTarget, setDeactivateTarget] = useState(null);
  const [deactivateForm, setDeactivateForm] = useState({ status: 'inactive', reason: '' });
  const [replaceTarget, setReplaceTarget] = useState(null);
  const [replaceForm, setReplaceForm] = useState({ licensor: '', contract_reference: '', rights_start_date: '', rights_end_date: '', territory_codes: '', notes: '' });
  const canSchedule = hasPermission(user, 'content.schedule');
  const currentContentKey = `${contentType}:${contentId.trim()}`;
  const isLoaded = Boolean(contentId.trim()) && loadedContentKey === currentContentKey;
  const hasSchedule = Boolean(startsAt || endsAt);
  const isDirty = baseline
    ? JSON.stringify({ startsAt, endsAt, allowedCountryCodes }) !== JSON.stringify(baseline)
    : false;

  useEffect(() => {
    let active = true;
    rbacApi.contentRightsContracts({ expiring_days: 90, per_page: 100 })
      .then((result) => { if (active) setExpiringRights(result.data || []); })
      .catch(() => { if (active) setExpiringRights([]); });
    return () => { active = false; };
  }, []);

  const resetLoadedWindow = () => {
    setStartsAt('');
    setEndsAt('');
    setAllowedCountryCodes('');
    setBaseline(null);
    setLoadedContentKey('');
    setError('');
    setMessage('');
  };

  const loadWindow = async (event) => {
    event.preventDefault();
    const requestedType = contentType;
    const requestedId = contentId.trim();
    if (!requestedId) return;

    setBusyAction('load');
    setError('');
    setMessage('');
    setLoadedContentKey('');
    try {
      const response = await rbacApi.contentLicenseWindow(requestedType, requestedId);
      const nextWindow = {
        startsAt: toUtcInput(response.data?.starts_at),
        endsAt: toUtcInput(response.data?.ends_at),
        allowedCountryCodes: (response.data?.allowed_country_codes || []).join(', '),
      };
      setStartsAt(nextWindow.startsAt);
      setEndsAt(nextWindow.endsAt);
      setAllowedCountryCodes(nextWindow.allowedCountryCodes);
      setBaseline(nextWindow);
      setLoadedContentKey(`${requestedType}:${requestedId}`);
      const rights = await rbacApi.contentRightsContracts({ content_type: requestedType, content_id: requestedId, per_page: 100 });
      setContracts(rights.data || []);
      setMessage('Licensing settings loaded for this catalog item.');
    } catch (loadError) {
      resetLoadedWindow();
      setError(firstErrorMessage(loadError, 'The licensing settings could not be loaded.'));
    } finally {
      setBusyAction('');
    }
  };

  const saveWindow = async (event) => {
    event.preventDefault();
    const startsAtUtc = fromUtcInput(startsAt);
    const endsAtUtc = fromUtcInput(endsAt);
    const countryCodes = normalizeCountryCodes(allowedCountryCodes);

    if ((startsAt && !startsAtUtc) || (endsAt && !endsAtUtc)) {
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
      const response = await rbacApi.updateContentLicenseWindow(contentType, contentId.trim(), {
        starts_at: startsAtUtc,
        ends_at: endsAtUtc,
        allowed_country_codes: countryCodes,
      });
      const savedWindow = {
        startsAt: toUtcInput(response.data?.starts_at),
        endsAt: toUtcInput(response.data?.ends_at),
        allowedCountryCodes: (response.data?.allowed_country_codes || []).join(', '),
      };
      setStartsAt(savedWindow.startsAt);
      setEndsAt(savedWindow.endsAt);
      setAllowedCountryCodes(savedWindow.allowedCountryCodes);
      setBaseline(savedWindow);
      setMessage(
        'Licensing settings saved. Playback availability updates using UTC dates and the configured country allowlist.'
      );
    } catch (saveError) {
      setError(firstErrorMessage(saveError, 'The licensing settings could not be saved.'));
    } finally {
      setBusyAction('');
    }
  };

  const clearSchedule = async () => {
    setBusyAction('clear');
    setError('');
    setMessage('');
    try {
      await rbacApi.updateContentLicenseWindow(contentType, contentId.trim(), {
        starts_at: null,
        ends_at: null,
      });
      const clearedSchedule = { ...baseline, startsAt: '', endsAt: '' };
      setStartsAt('');
      setEndsAt('');
      setBaseline(clearedSchedule);
      setMessage('The date schedule was cleared. The country allowlist remains in effect.');
    } catch (clearError) {
      setError(firstErrorMessage(clearError, 'The schedule could not be cleared.'));
    } finally {
      setBusyAction('');
    }
  };

  const saveRightsContract = async () => {
    if (!isLoaded) return;
    setBusyAction('contract'); setError(''); setMessage('');
    try {
      const payload = {
        content_type: contentType, content_id: contentId.trim(), licensor: contractForm.licensor.trim(),
        contract_reference: contractForm.contract_reference.trim(), rights_start_date: contractForm.rights_start_date || null,
        rights_end_date: contractForm.rights_end_date || null,
        territory_codes: normalizeCountryCodes(contractForm.territory_codes), notes: contractForm.notes || null,
      };
      const created = await rbacApi.createContentRightsContract(payload);
      const selectedDocument = contractDocument;
      setContractForm({ licensor: '', contract_reference: '', rights_start_date: '', rights_end_date: '', territory_codes: '', notes: '' });
      setContractDocument(null);
      if (selectedDocument) await rbacApi.uploadContentRightsDocument(created.data.id, selectedDocument);
      const result = await rbacApi.contentRightsContracts({ content_type: contentType, content_id: contentId.trim(), per_page: 100 });
      setContracts(result.data || []);
      setMessage('Acquisition contract recorded. Territory/date conflicts are checked before saving.');
    } catch (contractError) {
      const latest = await rbacApi.contentRightsContracts({ content_type: contentType, content_id: contentId.trim(), per_page: 100 }).catch(() => null);
      if (latest) setContracts(latest.data || []);
      setError(firstErrorMessage(contractError, 'The rights contract could not be saved.'));
    } finally { setBusyAction(''); }
  };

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

              <Stack component="form" onSubmit={loadWindow} spacing={2}>
                <Grid container spacing={1.5} alignItems="flex-start">
                  <Grid item xs={12} sm={5} md={4}>
                    <TextField
                      select
                      fullWidth
                      label="Content type"
                      value={contentType}
                      onChange={(event) => {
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
                    </TextField>
                  </Grid>
                  <Grid item xs={12} sm={5} md={6}>
                    <TextField
                      required
                      fullWidth
                      label="Content ID"
                      placeholder="Paste the movie, episode, or video ID"
                      value={contentId}
                      onChange={(event) => {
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
              </Stack>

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
                    <TextField
                      fullWidth
                      type="datetime-local"
                      label="Starts at"
                      value={startsAt}
                      onChange={(event) => setStartsAt(event.target.value)}
                      InputLabelProps={{ shrink: true }}
                      inputProps={{ max: endsAt || undefined }}
                      disabled={!isLoaded || !canSchedule || Boolean(busyAction)}
                      helperText="Blank means playback is already available."
                    />
                  </Grid>
                  <Grid item xs={12} md={6}>
                    <TextField
                      fullWidth
                      type="datetime-local"
                      label="Ends at"
                      value={endsAt}
                      onChange={(event) => setEndsAt(event.target.value)}
                      InputLabelProps={{ shrink: true }}
                      inputProps={{ min: startsAt || undefined }}
                      disabled={!isLoaded || !canSchedule || Boolean(busyAction)}
                      helperText="Blank means playback does not expire."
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
                <TextField
                  fullWidth
                  label="ISO country codes"
                  placeholder="BD, MY, ID"
                  helperText="Enter two-letter country codes separated by commas. A trusted edge country signal is required for restricted content."
                  value={allowedCountryCodes}
                  onChange={(event) => setAllowedCountryCodes(event.target.value)}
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
                        type="button"
                        variant="contained"
                        onClick={saveWindow}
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
                    <Chip size="small" color={contract.status === 'active' ? 'success' : 'default'} label={contract.status || 'active'} />
                  </Stack>
                  <Typography variant="body2" color="text.secondary">{contract.rights_start_date || 'Open start'} – {contract.rights_end_date || 'No expiry'} · {contract.territory_codes.join(', ')}</Typography>
                  <Typography variant="caption" color="text.secondary">{contract.document_attached ? 'Contract document attached' : 'No document attached'}</Typography>
                </Box>
                <Stack direction="row" spacing={1} flexWrap="wrap" useFlexGap>
                  {contract.document_attached && <Button size="small" onClick={() => window.open(`/api/admin/content-rights/contracts/${contract.id}/document`, '_blank', 'noopener,noreferrer')}>Open contract</Button>}
                  {canSchedule && contract.status === 'active' && (
                    <>
                      <Button size="small" variant="outlined" disabled={Boolean(busyAction)} onClick={() => {
                        setReplaceTarget(contract);
                        setReplaceForm({
                          licensor: contract.licensor || '',
                          contract_reference: '',
                          rights_start_date: contract.rights_start_date || '',
                          rights_end_date: contract.rights_end_date || '',
                          territory_codes: (contract.territory_codes || []).join(', '),
                          notes: contract.notes || '',
                        });
                      }}>Replace</Button>
                      <Button size="small" color="error" disabled={Boolean(busyAction)} onClick={() => {
                        setDeactivateTarget(contract);
                        setDeactivateForm({ status: 'inactive', reason: '' });
                      }}>Deactivate</Button>
                    </>
                  )}
                </Stack>
              </Stack></CardContent></Card>)}
              {contracts.length === 0 && <Typography variant="body2" color="text.secondary">No acquisition contracts recorded for this item.</Typography>}
              {canSchedule && <><Divider /><Typography variant="subtitle1" fontWeight={650}>Add rights record</Typography><Grid container spacing={1.5}>
                <Grid item xs={12} md={6}><TextField fullWidth required label="Licensor / rights holder" value={contractForm.licensor} onChange={(event) => setContractForm({ ...contractForm, licensor: event.target.value })} /></Grid>
                <Grid item xs={12} md={6}><TextField fullWidth required label="Contract reference" value={contractForm.contract_reference} onChange={(event) => setContractForm({ ...contractForm, contract_reference: event.target.value })} /></Grid>
                <Grid item xs={12} md={6}><TextField fullWidth type="date" label="Rights start" InputLabelProps={{ shrink: true }} value={contractForm.rights_start_date} onChange={(event) => setContractForm({ ...contractForm, rights_start_date: event.target.value })} /></Grid>
                <Grid item xs={12} md={6}><TextField fullWidth type="date" label="Rights end / expiry" InputLabelProps={{ shrink: true }} value={contractForm.rights_end_date} onChange={(event) => setContractForm({ ...contractForm, rights_end_date: event.target.value })} /></Grid>
                <Grid item xs={12}><TextField fullWidth required label="Territory codes" placeholder="BD, MY, ID" helperText="ISO alpha-2 country codes. Overlapping active contracts for the same title are blocked." value={contractForm.territory_codes} onChange={(event) => setContractForm({ ...contractForm, territory_codes: event.target.value })} /></Grid>
                <Grid item xs={12}><TextField fullWidth multiline minRows={2} label="Internal rights notes" value={contractForm.notes} onChange={(event) => setContractForm({ ...contractForm, notes: event.target.value })} /></Grid>
                <Grid item xs={12}><Button component="label" variant="outlined">{contractDocument?.name || 'Attach contract (PDF, DOC, DOCX · max 25 MB)'}<input hidden type="file" accept=".pdf,.doc,.docx" onChange={(event) => setContractDocument(event.target.files?.[0] || null)} /></Button></Grid>
                <Grid item xs={12}><Button variant="contained" disabled={busyAction === 'contract' || !contractForm.licensor.trim() || !contractForm.contract_reference.trim() || !contractForm.territory_codes.trim()} onClick={saveRightsContract}>{busyAction === 'contract' ? 'Saving…' : 'Save acquisition record'}</Button></Grid>
              </Grid></>}
            </>}
          </Stack></CardContent>
        </Card>
      </Stack>

      <Dialog open={Boolean(deactivateTarget)} onClose={() => !busyAction && setDeactivateTarget(null)} fullWidth maxWidth="xs">
        <Box
          component="form"
          onSubmit={async (event) => {
            event.preventDefault();
            if (!deactivateTarget) return;
            setBusyAction('deactivate');
            setError('');
            setMessage('');
            try {
              await rbacApi.deactivateContentRightsContract(deactivateTarget.id, {
                status: deactivateForm.status,
                reason: deactivateForm.reason.trim() || null,
              });
              const [rights, expiring] = await Promise.all([
                rbacApi.contentRightsContracts({ content_type: contentType, content_id: contentId.trim(), per_page: 100 }),
                rbacApi.contentRightsContracts({ expiring_days: 90, per_page: 100 }),
              ]);
              setContracts(rights.data || []);
              setExpiringRights(expiring.data || []);
              setDeactivateTarget(null);
              setMessage('Rights contract deactivated.');
            } catch (actionError) {
              setError(firstErrorMessage(actionError, 'Could not deactivate rights contract.'));
            } finally {
              setBusyAction('');
            }
          }}
        >
          <DialogTitle>Deactivate rights contract</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                Deactivate <strong>{deactivateTarget?.licensor} · {deactivateTarget?.contract_reference}</strong>.
              </Typography>
              <TextField
                select
                fullWidth
                label="Target status"
                value={deactivateForm.status}
                onChange={(event) => setDeactivateForm({ ...deactivateForm, status: event.target.value })}
              >
                <MenuItem value="inactive">Inactive</MenuItem>
                <MenuItem value="terminated">Terminated</MenuItem>
              </TextField>
              <TextField
                fullWidth
                multiline
                minRows={2}
                label="Reason (optional)"
                value={deactivateForm.reason}
                onChange={(event) => setDeactivateForm({ ...deactivateForm, reason: event.target.value })}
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
        </Box>
      </Dialog>

      <Dialog open={Boolean(replaceTarget)} onClose={() => !busyAction && setReplaceTarget(null)} fullWidth maxWidth="sm">
        <Box
          component="form"
          onSubmit={async (event) => {
            event.preventDefault();
            if (!replaceTarget) return;
            setBusyAction('replace');
            setError('');
            setMessage('');
            try {
              await rbacApi.replaceContentRightsContract(replaceTarget.id, {
                content_type: contentType,
                content_id: contentId.trim(),
                licensor: replaceForm.licensor.trim(),
                contract_reference: replaceForm.contract_reference.trim(),
                rights_start_date: replaceForm.rights_start_date || null,
                rights_end_date: replaceForm.rights_end_date || null,
                territory_codes: normalizeCountryCodes(replaceForm.territory_codes),
                notes: replaceForm.notes.trim() || null,
              });
              const [rights, expiring] = await Promise.all([
                rbacApi.contentRightsContracts({ content_type: contentType, content_id: contentId.trim(), per_page: 100 }),
                rbacApi.contentRightsContracts({ expiring_days: 90, per_page: 100 }),
              ]);
              setContracts(rights.data || []);
              setExpiringRights(expiring.data || []);
              setReplaceTarget(null);
              setMessage('Rights contract replaced.');
            } catch (actionError) {
              setError(firstErrorMessage(actionError, 'Could not replace rights contract.'));
            } finally {
              setBusyAction('');
            }
          }}
        >
          <DialogTitle>Replace rights contract</DialogTitle>
          <DialogContent>
            <Stack spacing={2} sx={{ pt: 1 }}>
              <Typography variant="body2" color="text.secondary">
                Replacing <strong>{replaceTarget?.licensor} · {replaceTarget?.contract_reference}</strong> will mark it inactive and create a new active contract.
              </Typography>
              <Grid container spacing={1.5}>
                <Grid item xs={12} md={6}><TextField fullWidth required label="Licensor / rights holder" value={replaceForm.licensor} onChange={(e) => setReplaceForm({ ...replaceForm, licensor: e.target.value })} /></Grid>
                <Grid item xs={12} md={6}><TextField fullWidth required label="New contract reference" value={replaceForm.contract_reference} onChange={(e) => setReplaceForm({ ...replaceForm, contract_reference: e.target.value })} /></Grid>
                <Grid item xs={12} md={6}><TextField fullWidth type="date" label="Rights start" InputLabelProps={{ shrink: true }} value={replaceForm.rights_start_date} onChange={(e) => setReplaceForm({ ...replaceForm, rights_start_date: e.target.value })} /></Grid>
                <Grid item xs={12} md={6}><TextField fullWidth type="date" label="Rights end / expiry" InputLabelProps={{ shrink: true }} value={replaceForm.rights_end_date} onChange={(e) => setReplaceForm({ ...replaceForm, rights_end_date: e.target.value })} /></Grid>
                <Grid item xs={12}><TextField fullWidth required label="Territory codes" placeholder="BD, MY, ID" value={replaceForm.territory_codes} onChange={(e) => setReplaceForm({ ...replaceForm, territory_codes: e.target.value })} /></Grid>
                <Grid item xs={12}><TextField fullWidth multiline minRows={2} label="Internal rights notes" value={replaceForm.notes} onChange={(e) => setReplaceForm({ ...replaceForm, notes: e.target.value })} /></Grid>
              </Grid>
            </Stack>
          </DialogContent>
          <DialogActions sx={{ px: 3, pb: 2.5 }}>
            <Button onClick={() => setReplaceTarget(null)} disabled={Boolean(busyAction)}>Cancel</Button>
            <Button type="submit" variant="contained" disabled={Boolean(busyAction) || !replaceForm.licensor.trim() || !replaceForm.contract_reference.trim() || !replaceForm.territory_codes.trim()}>
              {busyAction === 'replace' ? 'Replacing…' : 'Replace contract'}
            </Button>
          </DialogActions>
        </Box>
      </Dialog>
    </DashboardContent>
  );
}
