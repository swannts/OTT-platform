'use client';

import { useCallback, useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import Chip from '@mui/material/Chip';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import FormControlLabel from '@mui/material/FormControlLabel';
import IconButton from '@mui/material/IconButton';
import MenuItem from '@mui/material/MenuItem';
import Radio from '@mui/material/Radio';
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

const TYPES = ['content', 'production', 'distributor', 'advertising', 'affiliate', 'corporate', 'institutional', 'promotional', 'other'];
const blankContact = () => ({ name: '', role_title: '', email: '', phone: '', is_primary: true });
const blankPartner = () => ({ legal_name: '', display_name: '', partner_type: 'content', country_code: '', website_url: '', overview: '', notes: '', contacts: [blankContact()], reason: '' });
const humanize = (value) => String(value || '').replaceAll('_', ' ');
const firstError = (error) => Object.values(error.response?.data?.errors || {}).flat()[0] || error.response?.data?.message || 'The partner operation could not be completed.';

export function PartnerDirectoryPage() {
  const { user } = useAuthContext();
  const canView = hasPermission(user, 'partners.directory.view') || hasPermission(user, 'partners.directory.manage') || hasPermission(user, 'partners.directory.approve');
  const canManage = hasPermission(user, 'partners.directory.manage');
  const canApprove = hasPermission(user, 'partners.directory.approve');
  const [rows, setRows] = useState([]);
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
  const [search, setSearch] = useState('');
  const [status, setStatus] = useState('');
  const [partnerType, setPartnerType] = useState('');
  const [page, setPage] = useState(0);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [editor, setEditor] = useState(null);
  const [detail, setDetail] = useState(null);
  const [form, setForm] = useState(blankPartner());
  const [reviewTarget, setReviewTarget] = useState(null);
  const [submitTarget, setSubmitTarget] = useState(null);
  const [submitReason, setSubmitReason] = useState('');
  const [decision, setDecision] = useState('active');
  const [decisionReason, setDecisionReason] = useState('');

  const load = useCallback(async () => {
    if (!canView) return;
    setLoading(true);
    try {
      const result = await rbacApi.listPartners({ page: page + 1, per_page: 25, ...(search.trim().length >= 2 ? { search: search.trim() } : {}), ...(status ? { status } : {}), ...(partnerType ? { partner_type: partnerType } : {}) });
      setRows(result.data || []);
      setMeta(result.meta || { current_page: 1, last_page: 1, total: 0 });
      setError('');
    } catch (cause) { setError(firstError(cause)); }
    finally { setLoading(false); }
  }, [canView, page, partnerType, search, status]);

  useEffect(() => { load(); }, [load]);

  const run = async (operation, success) => {
    setBusy(true); setError(''); setNotice('');
    try {
      await operation();
      setEditor(null); setDetail(null); setReviewTarget(null); setSubmitTarget(null); setNotice(success); await load();
    } catch (cause) { setError(firstError(cause)); }
    finally { setBusy(false); }
  };

  const openCreate = () => { setForm(blankPartner()); setEditor('new'); setError(''); };
  const openEdit = async (row) => {
    setBusy(true); setError('');
    try {
      const result = await rbacApi.getPartner(row.id);
      const partner = result.data;
      setForm({ legal_name: partner.legal_name || '', display_name: partner.display_name || '', partner_type: partner.partner_type, country_code: partner.country_code || '', website_url: partner.website_url || '', overview: partner.overview || '', notes: partner.notes || '', contacts: partner.contacts?.map((contact) => ({ ...contact })) || [blankContact()], reason: '' });
      setEditor(partner);
    } catch (cause) { setError(firstError(cause)); }
    finally { setBusy(false); }
  };

  const openDetails = async (row) => {
    setBusy(true); setError('');
    try { setDetail((await rbacApi.getPartner(row.id)).data); }
    catch (cause) { setError(firstError(cause)); }
    finally { setBusy(false); }
  };

  const updateContact = (index, key, value) => setForm((current) => ({
    ...current,
    contacts: current.contacts.map((contact, currentIndex) => ({ ...contact, ...(currentIndex === index ? { [key]: value } : {}) })),
  }));

  const setPrimary = (index) => setForm((current) => ({
    ...current,
    contacts: current.contacts.map((contact, currentIndex) => ({ ...contact, is_primary: currentIndex === index })),
  }));

  const removeContact = (index) => setForm((current) => {
    const contacts = current.contacts.filter((_, contactIndex) => contactIndex !== index).map((contact) => ({ ...contact }));
    if (!contacts.some((contact) => contact.is_primary)) contacts[0].is_primary = true;
    return { ...current, contacts };
  });

  const savePartner = async (event) => {
    event.preventDefault();
    const payload = { ...form, country_code: form.country_code.trim().toUpperCase() || null, contacts: form.contacts.map(({ id, ...contact }) => contact) };
    const operation = editor === 'new' ? () => rbacApi.createPartner(payload) : () => rbacApi.updatePartner(editor.id, payload);
    await run(operation, editor === 'new' ? 'Partner draft created.' : 'Partner record updated and audited.');
  };

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view partner records.</Alert></DashboardContent>;

  return <DashboardContent>
    <Stack spacing={2.5}>
      <RbacPageHeader title="Partner directory" description="Maintain commercial partner contacts and route onboarding through independent review." action={canManage ? <Button variant="contained" onClick={openCreate}>Add partner</Button> : null} />
      <Alert severity="info">Approval activates a directory record only. Contracts, commissions, revenue shares, statements, and settlements are managed separately and are not created here.</Alert>
      {error && <Alert severity="error" onClose={() => setError('')}>{error}</Alert>}
      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      <Card sx={{ p: 2 }}><Stack direction={{ xs: 'column', lg: 'row' }} spacing={1.5}>
        <TextField size="small" label="Search partners" value={search} onChange={(event) => { setSearch(event.target.value); setPage(0); }} fullWidth />
        <TextField select size="small" label="Partner type" value={partnerType} onChange={(event) => { setPartnerType(event.target.value); setPage(0); }} sx={{ minWidth: 180 }}><MenuItem value="">All types</MenuItem>{TYPES.map((type) => <MenuItem key={type} value={type}>{humanize(type)}</MenuItem>)}</TextField>
        <TextField select size="small" label="Onboarding status" value={status} onChange={(event) => { setStatus(event.target.value); setPage(0); }} sx={{ minWidth: 180 }}><MenuItem value="">All statuses</MenuItem>{['draft', 'in_review', 'active', 'rejected'].map((value) => <MenuItem key={value} value={value}>{humanize(value)}</MenuItem>)}</TextField>
      </Stack></Card>
      <TableContainer component={Card}><Table size="small">
        <TableHead><TableRow><TableCell>Partner</TableCell><TableCell>Type</TableCell><TableCell>Country</TableCell><TableCell>Contacts</TableCell><TableCell>Status</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
        <TableBody>
          {loading && <TableRow><TableCell colSpan={6} align="center" sx={{ py: 4 }}>Loading partners…</TableCell></TableRow>}
          {!loading && rows.map((partner) => <TableRow hover key={partner.id}>
            <TableCell><Typography variant="subtitle2">{partner.display_name || partner.legal_name}</Typography><Typography variant="caption" color="text.secondary">{partner.legal_name}</Typography></TableCell>
            <TableCell>{humanize(partner.partner_type)}</TableCell><TableCell>{partner.country_code || '—'}</TableCell><TableCell>{partner.contact_count ?? 0}</TableCell>
            <TableCell><Chip size="small" color={partner.status === 'active' ? 'success' : partner.status === 'rejected' ? 'error' : 'default'} label={humanize(partner.status)} /></TableCell>
            <TableCell align="right"><Stack direction="row" spacing={0.5} justifyContent="flex-end">
              <Button size="small" onClick={() => openDetails(partner)}>Details</Button>
              {canManage && partner.status !== 'in_review' && <Button size="small" onClick={() => openEdit(partner)}>Edit</Button>}
              {canManage && ['draft', 'rejected'].includes(partner.status) && <Button size="small" onClick={() => { setSubmitTarget(partner); setSubmitReason(''); }}>Submit</Button>}
              {canApprove && partner.status === 'in_review' && <Button size="small" onClick={() => { setReviewTarget(partner); setDecision('active'); setDecisionReason(''); }}>Review</Button>}
            </Stack></TableCell>
          </TableRow>)}
          {!loading && rows.length === 0 && <TableRow><TableCell colSpan={6} align="center"><Typography color="text.secondary" sx={{ py: 4 }}>No partner records match these filters.</Typography></TableCell></TableRow>}
        </TableBody>
      </Table><TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, value) => setPage(value)} /></TableContainer>
    </Stack>

    <Dialog open={Boolean(detail)} onClose={() => !busy && setDetail(null)} fullWidth maxWidth="md">
      <DialogTitle>{detail?.display_name || detail?.legal_name || 'Partner details'}</DialogTitle>
      {detail && <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap"><Chip label={humanize(detail.partner_type)} /><Chip color={detail.status === 'active' ? 'success' : 'default'} label={humanize(detail.status)} />{detail.country_code && <Chip label={detail.country_code} />}</Stack>
        <Typography variant="body2"><strong>Legal name:</strong> {detail.legal_name}</Typography>
        {detail.website_url && <Typography variant="body2"><strong>Website:</strong> {detail.website_url}</Typography>}
        {detail.overview && <Typography variant="body2">{detail.overview}</Typography>}
        {detail.notes && <Typography variant="body2" color="text.secondary">Internal notes: {detail.notes}</Typography>}
        {detail.submission_reason && <Typography variant="body2" color="text.secondary">Submission reason: {detail.submission_reason}</Typography>}
        {detail.decision_reason && <Typography variant="body2" color="text.secondary">Decision: {detail.decision_reason}</Typography>}
        <Typography variant="subtitle1">Contacts</Typography>
        {(detail.contacts || []).map((contact) => <Card variant="outlined" key={contact.id} sx={{ p: 1.5 }}>
          <Stack spacing={0.5}><Stack direction="row" spacing={1} alignItems="center"><Typography variant="subtitle2">{contact.name}</Typography>{contact.is_primary && <Chip size="small" label="Primary" color="primary" />}</Stack>
            {contact.role_title && <Typography variant="body2" color="text.secondary">{contact.role_title}</Typography>}
            <Typography variant="body2">{[contact.email, contact.phone].filter(Boolean).join(' · ')}</Typography>
          </Stack>
        </Card>)}
      </Stack></DialogContent>}
      <DialogActions><Button onClick={() => setDetail(null)} disabled={busy}>Close</Button></DialogActions>
    </Dialog>

    <Dialog open={Boolean(editor)} onClose={() => !busy && setEditor(null)} fullWidth maxWidth="md">
      <Box component="form" onSubmit={savePartner}>
        <DialogTitle>{editor === 'new' ? 'Add commercial partner' : `Edit ${editor?.display_name || editor?.legal_name}`}</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Alert severity="info">This form stores partner directory information only. Do not enter negotiated rates, bank details, or settlement instructions.</Alert>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
            <TextField required fullWidth label="Legal name" value={form.legal_name} onChange={(event) => setForm((current) => ({ ...current, legal_name: event.target.value }))} inputProps={{ maxLength: 180 }} />
            <TextField fullWidth label="Display name" value={form.display_name} onChange={(event) => setForm((current) => ({ ...current, display_name: event.target.value }))} inputProps={{ maxLength: 180 }} />
          </Stack>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
            <TextField required select fullWidth label="Partner type" value={form.partner_type} onChange={(event) => setForm((current) => ({ ...current, partner_type: event.target.value }))}>{TYPES.map((type) => <MenuItem key={type} value={type}>{humanize(type)}</MenuItem>)}</TextField>
            <TextField fullWidth label="Country code" value={form.country_code} onChange={(event) => setForm((current) => ({ ...current, country_code: event.target.value.toUpperCase() }))} inputProps={{ maxLength: 2 }} />
          </Stack>
          <TextField fullWidth label="Website" value={form.website_url} onChange={(event) => setForm((current) => ({ ...current, website_url: event.target.value }))} inputProps={{ maxLength: 2048 }} />
          <TextField multiline minRows={2} label="Partner overview" value={form.overview} onChange={(event) => setForm((current) => ({ ...current, overview: event.target.value }))} inputProps={{ maxLength: 5000 }} />
          <TextField multiline minRows={2} label="Internal notes" value={form.notes} onChange={(event) => setForm((current) => ({ ...current, notes: event.target.value }))} inputProps={{ maxLength: 5000 }} />
          <Stack spacing={1}>
            <Typography variant="subtitle1">Partner contacts</Typography>
            {form.contacts.map((contact, index) => <Card variant="outlined" key={contact.id || index} sx={{ p: 1.5 }}><Stack spacing={1.5}>
              <Stack direction="row" justifyContent="space-between" alignItems="center"><Typography variant="subtitle2">Contact {index + 1}</Typography><IconButton aria-label={`Remove contact ${index + 1}`} disabled={form.contacts.length <= 1} onClick={() => removeContact(index)}>×</IconButton></Stack>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
                <TextField required fullWidth size="small" label="Name" value={contact.name} onChange={(event) => updateContact(index, 'name', event.target.value)} inputProps={{ maxLength: 160 }} />
                <TextField fullWidth size="small" label="Role / title" value={contact.role_title || ''} onChange={(event) => updateContact(index, 'role_title', event.target.value)} inputProps={{ maxLength: 120 }} />
              </Stack>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
                <TextField fullWidth size="small" label="Email" value={contact.email || ''} onChange={(event) => updateContact(index, 'email', event.target.value)} inputProps={{ maxLength: 254 }} />
                <TextField fullWidth size="small" label="Phone" value={contact.phone || ''} onChange={(event) => updateContact(index, 'phone', event.target.value)} inputProps={{ maxLength: 40 }} />
              </Stack>
              <FormControlLabel control={<Radio checked={contact.is_primary} onChange={() => setPrimary(index)} />} label="Primary contact" />
              <Typography variant="caption" color="text.secondary">Provide an email or phone number. Contact details are visible only to authorized partner administrators.</Typography>
            </Stack></Card>)}
            <Button type="button" variant="outlined" onClick={() => setForm((current) => ({ ...current, contacts: [...current.contacts, { ...blankContact(), is_primary: false }] }))} disabled={form.contacts.length >= 20}>Add contact</Button>
          </Stack>
          <TextField required multiline minRows={2} label="Reason for this change" value={form.reason} onChange={(event) => setForm((current) => ({ ...current, reason: event.target.value }))} inputProps={{ minLength: 8, maxLength: 1000 }} />
        </Stack></DialogContent>
        <DialogActions><Button type="button" onClick={() => setEditor(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" disabled={busy || form.legal_name.trim().length < 2 || form.reason.trim().length < 8 || form.contacts.filter((contact) => contact.is_primary).length !== 1}>{editor?.status === 'active' ? 'Save changes' : 'Save draft'}</Button></DialogActions>
      </Box>
    </Dialog>

    <Dialog open={Boolean(submitTarget)} onClose={() => !busy && setSubmitTarget(null)} fullWidth maxWidth="sm">
      <DialogTitle>Submit partner for review</DialogTitle>
      <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Typography>{submitTarget?.display_name || submitTarget?.legal_name}</Typography>
        <TextField required multiline minRows={3} label="Submission reason" value={submitReason} onChange={(event) => setSubmitReason(event.target.value)} inputProps={{ minLength: 8, maxLength: 1000 }} />
      </Stack></DialogContent>
      <DialogActions><Button onClick={() => setSubmitTarget(null)} disabled={busy}>Cancel</Button><Button variant="contained" disabled={busy || submitReason.trim().length < 8} onClick={() => run(() => rbacApi.submitPartner(submitTarget.id, { reason: submitReason }), 'Partner submitted for independent review.')}>Submit for review</Button></DialogActions>
    </Dialog>

    <Dialog open={Boolean(reviewTarget)} onClose={() => !busy && setReviewTarget(null)} fullWidth maxWidth="sm">
      <DialogTitle>Review partner onboarding</DialogTitle>
      <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Typography>{reviewTarget?.display_name || reviewTarget?.legal_name}</Typography>
        <TextField select label="Decision" value={decision} onChange={(event) => setDecision(event.target.value)}><MenuItem value="active">Approve directory onboarding</MenuItem><MenuItem value="rejected">Return as rejected</MenuItem></TextField>
        <TextField required multiline minRows={3} label="Decision reason" value={decisionReason} onChange={(event) => setDecisionReason(event.target.value)} inputProps={{ minLength: 8, maxLength: 1000 }} />
      </Stack></DialogContent>
      <DialogActions><Button onClick={() => setReviewTarget(null)} disabled={busy}>Cancel</Button><Button variant="contained" disabled={busy || decisionReason.trim().length < 8} onClick={() => run(() => rbacApi.decidePartner(reviewTarget.id, { decision, reason: decisionReason }), decision === 'active' ? 'Partner onboarding approved.' : 'Partner onboarding rejected.')}>Record decision</Button></DialogActions>
    </Dialog>
  </DashboardContent>;
}
