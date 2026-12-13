'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import Alert from '@mui/material/Alert';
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
import Typography from '@mui/material/Typography';

import { Form, Field } from 'src/components/hook-form';
import { TableSkeletonRows } from 'src/components/skeletons';
import { StatusChip, ActionButton, getStatusColor } from 'src/components/status';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { PERMISSIONS, hasPermission } from 'src/features/rbac/permissions';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  clearSliceErrors,
  createPartner,
  decidePartner,
  fetchPartner,
  fetchPartners,
  selectRbac,
  submitPartner,
  updatePartner,
} from 'src/store/slices/rbacSlice';
import { RbacPageHeader } from './RbacPageHeader';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import { EntityAnalyticsDrawer } from 'src/features/analytics/components/EntityAnalyticsDrawer';
import { RowActionsMenu } from 'src/components/row-actions-menu';

const TYPES = ['content', 'production', 'distributor', 'advertising', 'affiliate', 'corporate', 'institutional', 'promotional', 'other'];
const blankContact = () => ({ name: '', role_title: '', email: '', phone: '', is_primary: true });
const blankPartner = () => ({ legal_name: '', display_name: '', partner_type: 'content', country_code: '', website_url: '', overview: '', notes: '', contacts: [blankContact()], reason: '' });
const humanize = (value) => String(value || '').replaceAll('_', ' ');
const firstError = (error) => (typeof error === 'string' ? error : Object.values(error?.response?.data?.errors || {}).flat()[0] || error?.response?.data?.message || error?.message || 'The partner operation could not be completed.');

const PartnerContactSchema = zod.object({
  id: zod.any().optional(),
  name: zod.string().trim().min(1, 'Contact name is required.').max(160),
  role_title: zod.string().max(120).optional().default(''),
  email: zod.string().max(254).optional().default(''),
  phone: zod.string().max(40).optional().default(''),
  is_primary: zod.boolean().default(false),
});

const PartnerSchema = zod.object({
  legal_name: zod.string().trim().min(2, 'Legal name must be at least 2 characters.').max(180),
  display_name: zod.string().max(180).optional().default(''),
  partner_type: zod.string().min(1),
  country_code: zod.string().max(2).optional().default(''),
  website_url: zod.string().max(2048).optional().default(''),
  overview: zod.string().max(5000).optional().default(''),
  notes: zod.string().max(5000).optional().default(''),
  contacts: zod.array(PartnerContactSchema).min(1),
  reason: zod.string().trim().min(8, 'Reason must be at least 8 characters.').max(1000),
});

const SubmitPartnerSchema = zod.object({
  reason: zod.string().trim().min(8, 'Submission reason must be at least 8 characters.').max(1000),
});

const ReviewPartnerSchema = zod.object({
  decision: zod.string().min(1),
  reason: zod.string().trim().min(8, 'Decision reason must be at least 8 characters.').max(1000),
});

export function PartnerDirectoryPage() {
  const dispatch = useAppDispatch();
  const { data: partnersResult, loading, error: fetchError } = useAppSelector((state) => selectRbac(state).partners);
  const { user } = useAuthContext();
  const canView = hasPermission(user, PERMISSIONS.PARTNERS_DIRECTORY_VIEW) || hasPermission(user, PERMISSIONS.PARTNERS_DIRECTORY_MANAGE) || hasPermission(user, PERMISSIONS.PARTNERS_DIRECTORY_APPROVE);
  const canManage = hasPermission(user, PERMISSIONS.PARTNERS_DIRECTORY_MANAGE);
  const canApprove = hasPermission(user, PERMISSIONS.PARTNERS_DIRECTORY_APPROVE);
  const rows = partnersResult?.data || [];
  const meta = partnersResult?.meta || { current_page: 1, last_page: 1, total: 0 };
  const [search, setSearch] = useState('');
  const [status, setStatus] = useState('');
  const [partnerType, setPartnerType] = useState('');
  const [page, setPage] = useState(0);
  const [busy, setBusy] = useState(false);
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const error = actionError || fetchError;
  const [editor, setEditor] = useState(null);
  const [detail, setDetail] = useState(null);
  const [reviewTarget, setReviewTarget] = useState(null);
  const [submitTarget, setSubmitTarget] = useState(null);
  const [analyticsTarget, setAnalyticsTarget] = useState(null);

  const filterMethods = useForm({ defaultValues: { search: '', partner_type: '', status: '' } });
  const editorMethods = useForm({ resolver: zodResolver(PartnerSchema), defaultValues: blankPartner() });
  const submitMethods = useForm({ resolver: zodResolver(SubmitPartnerSchema), defaultValues: { reason: '' } });
  const reviewMethods = useForm({ resolver: zodResolver(ReviewPartnerSchema), defaultValues: { decision: 'active', reason: '' } });

  const watchedContacts = editorMethods.watch('contacts') || [];
  const watchedLegalName = editorMethods.watch('legal_name');
  const watchedReason = editorMethods.watch('reason');
  const watchedSubmitReason = submitMethods.watch('reason');
  const watchedDecisionReason = reviewMethods.watch('reason');

  const load = useCallback(() => {
    if (!canView) return Promise.resolve();
    return dispatch(
      fetchPartners({
        page: page + 1,
        per_page: 25,
        ...(search.trim().length >= 2 ? { search: search.trim() } : {}),
        ...(status ? { status } : {}),
        ...(partnerType ? { partner_type: partnerType } : {}),
      })
    );
  }, [canView, dispatch, page, partnerType, search, status]);

  useEffect(() => { load(); }, [load]);

  const run = async (operation, success) => {
    setBusy(true); setActionError(''); setNotice('');
    try {
      await operation();
      setEditor(null); setDetail(null); setReviewTarget(null); setSubmitTarget(null); setNotice(success); await load();
    } catch (cause) { setActionError(firstError(cause)); }
    finally { setBusy(false); }
  };

  const openCreate = () => { editorMethods.reset(blankPartner()); setEditor('new'); setActionError(''); };
  const openEdit = async (row) => {
    setBusy(true); setActionError('');
    try {
      const result = await dispatch(fetchPartner(row.id)).unwrap();
      const partner = result.data;
      editorMethods.reset({
        legal_name: partner.legal_name || '',
        display_name: partner.display_name || '',
        partner_type: partner.partner_type,
        country_code: partner.country_code || '',
        website_url: partner.website_url || '',
        overview: partner.overview || '',
        notes: partner.notes || '',
        contacts: partner.contacts?.length
          ? partner.contacts.map((contact) => ({
            ...contact,
            role_title: contact.role_title || '',
            email: contact.email || '',
            phone: contact.phone || '',
          }))
          : [blankContact()],
        reason: '',
      });
      setEditor(partner);
    } catch (cause) { setActionError(firstError(cause)); }
    finally { setBusy(false); }
  };

  const openDetails = async (row) => {
    setBusy(true); setActionError('');
    try { setDetail((await dispatch(fetchPartner(row.id)).unwrap()).data); }
    catch (cause) { setActionError(firstError(cause)); }
    finally { setBusy(false); }
  };

  const setPrimary = (index) => {
    const current = editorMethods.getValues('contacts') || [];
    editorMethods.setValue('contacts', current.map((contact, currentIndex) => ({ ...contact, is_primary: currentIndex === index })));
  };

  const removeContact = (index) => {
    const current = editorMethods.getValues('contacts') || [];
    const contacts = current.filter((_, contactIndex) => contactIndex !== index).map((contact) => ({ ...contact }));
    if (contacts.length && !contacts.some((contact) => contact.is_primary)) contacts[0].is_primary = true;
    editorMethods.setValue('contacts', contacts);
  };

  const savePartner = editorMethods.handleSubmit(async (formData) => {
    const payload = {
      ...formData,
      country_code: (formData.country_code || '').trim().toUpperCase() || null,
      contacts: (formData.contacts || []).map(({ id, ...contact }) => contact),
    };
    const operation = editor === 'new' ? () => dispatch(createPartner(payload)).unwrap() : () => dispatch(updatePartner({ id: editor.id, data: payload })).unwrap();
    await run(operation, editor === 'new' ? 'Partner draft created.' : 'Partner record updated and audited.');
  });

  const submitForReview = submitMethods.handleSubmit(async (formData) => {
    if (!submitTarget) return;
    await run(() => dispatch(submitPartner({ id: submitTarget.id, data: { reason: formData.reason.trim() } })).unwrap(), 'Partner submitted for independent review.');
  });

  const recordReviewDecision = reviewMethods.handleSubmit(async (formData) => {
    if (!reviewTarget) return;
    await run(
      () => dispatch(decidePartner({ id: reviewTarget.id, data: { decision: formData.decision, reason: formData.reason.trim() } })).unwrap(),
      formData.decision === 'active' ? 'Partner onboarding approved.' : 'Partner onboarding rejected.'
    );
  });

  if (!canView) return <DashboardContent><Alert severity="error">You do not have permission to view partner records.</Alert></DashboardContent>;

  return <DashboardContent>
    <Stack spacing={2.5}>
      <RbacPageHeader title="Partner directory" description="Maintain commercial partner contacts and route onboarding through independent review." action={canManage ? <Button variant="contained" onClick={openCreate}>Add partner</Button> : null} />
      <SectionAnalyticsSummary domain="partners" defaultOpen={false} />
      <Alert severity="info">Approval activates a directory record only. Contracts, commissions, revenue shares, statements, and settlements are managed separately and are not created here.</Alert>
      {error && <Alert severity="error" onClose={() => { setActionError(''); dispatch(clearSliceErrors()); }}>{error}</Alert>}
      {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}
      <Card sx={{ p: 2 }}>
        <Form methods={filterMethods} onSubmit={(event) => event.preventDefault()}>
          <Stack direction={{ xs: 'column', lg: 'row' }} spacing={1.5}>
            <Field.Text
              name="search"
              size="small"
              label="Search partners"
              onChange={(event) => {
                filterMethods.setValue('search', event.target.value);
                setSearch(event.target.value);
                setPage(0);
              }}
            />
            <Field.Select
              name="partner_type"
              size="small"
              label="Partner type"
              fullWidth={false}
              onChange={(event) => {
                filterMethods.setValue('partner_type', event.target.value);
                setPartnerType(event.target.value);
                setPage(0);
              }}
              sx={{ minWidth: 180 }}
            >
              <MenuItem value="">All types</MenuItem>{TYPES.map((type) => <MenuItem key={type} value={type}>{humanize(type)}</MenuItem>)}
            </Field.Select>
            <Field.Select
              name="status"
              size="small"
              label="Onboarding status"
              fullWidth={false}
              onChange={(event) => {
                filterMethods.setValue('status', event.target.value);
                setStatus(event.target.value);
                setPage(0);
              }}
              sx={{ minWidth: 180 }}
            >
              <MenuItem value="">All statuses</MenuItem>{['draft', 'in_review', 'active', 'rejected'].map((value) => <MenuItem key={value} value={value}>{humanize(value)}</MenuItem>)}
            </Field.Select>
          </Stack>
        </Form>
      </Card>
      <TableContainer component={Card}><Table size="small">
        <TableHead><TableRow><TableCell>Partner</TableCell><TableCell>Type</TableCell><TableCell>Country</TableCell><TableCell>Contacts</TableCell><TableCell>Status</TableCell><TableCell align="right">Actions</TableCell></TableRow></TableHead>
        <TableBody>
          {loading && <TableSkeletonRows columns={6} rows={5} hasAvatar={false} hasAction />}
          {!loading && rows.map((partner) => <TableRow hover key={partner.id}>
            <TableCell><Typography variant="subtitle2">{partner.display_name || partner.legal_name}</Typography><Typography variant="caption" color="text.secondary">{partner.legal_name}</Typography></TableCell>
            <TableCell>{humanize(partner.partner_type)}</TableCell><TableCell>{partner.country_code || '—'}</TableCell><TableCell>{partner.contact_count ?? 0}</TableCell>
            <TableCell><StatusChip status={partner.status} /></TableCell>
            <TableCell align="right"><RowActionsMenu><Stack direction="row" spacing={0.5} justifyContent="flex-end">
              <ActionButton action="analytics" onClick={() => setAnalyticsTarget(partner)}>Analytics</ActionButton>
              <ActionButton action="details" onClick={() => openDetails(partner)}>Details</ActionButton>
              {canManage && partner.status !== 'in_review' && <ActionButton action="edit" onClick={() => openEdit(partner)}>Edit</ActionButton>}
              {canManage && ['draft', 'rejected'].includes(partner.status) && <ActionButton action="submit" onClick={() => { setSubmitTarget(partner); submitMethods.reset({ reason: '' }); }}>Submit</ActionButton>}
              {canApprove && partner.status === 'in_review' && <ActionButton action="review" onClick={() => { setReviewTarget(partner); reviewMethods.reset({ decision: 'active', reason: '' }); }}>Review</ActionButton>}
            </Stack></RowActionsMenu></TableCell>
          </TableRow>)}
          {!loading && rows.length === 0 && <TableRow><TableCell colSpan={6} align="center"><Typography color="text.secondary" sx={{ py: 4 }}>No partner records match these filters.</Typography></TableCell></TableRow>}
        </TableBody>
      </Table><TablePagination component="div" count={meta.total || 0} page={page} rowsPerPage={25} rowsPerPageOptions={[25]} onPageChange={(_, value) => setPage(value)} /></TableContainer>
    </Stack>

    <Dialog open={Boolean(detail)} onClose={() => !busy && setDetail(null)} fullWidth maxWidth="md">
      <DialogTitle>{detail?.display_name || detail?.legal_name || 'Partner details'}</DialogTitle>
      {detail && <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
        <Stack direction="row" spacing={1} useFlexGap flexWrap="wrap"><Chip label={humanize(detail.partner_type)} /><StatusChip status={detail.status} />{detail.country_code && <Chip label={detail.country_code} />}</Stack>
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
      <Form methods={editorMethods} onSubmit={savePartner}>
        <DialogTitle>{editor === 'new' ? 'Add commercial partner' : `Edit ${editor?.display_name || editor?.legal_name}`}</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Alert severity="info">This form stores partner directory information only. Do not enter negotiated rates, bank details, or settlement instructions.</Alert>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
            <Field.Text name="legal_name" required label="Legal name" inputProps={{ maxLength: 180 }} />
            <Field.Text name="display_name" label="Display name" inputProps={{ maxLength: 180 }} />
          </Stack>
          <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
            <Field.Select name="partner_type" required label="Partner type">{TYPES.map((type) => <MenuItem key={type} value={type}>{humanize(type)}</MenuItem>)}</Field.Select>
            <Field.Text name="country_code" label="Country code" onChange={(event) => editorMethods.setValue('country_code', event.target.value.toUpperCase())} inputProps={{ maxLength: 2 }} />
          </Stack>
          <Field.Text name="website_url" label="Website" inputProps={{ maxLength: 2048 }} />
          <Field.Text name="overview" multiline minRows={2} label="Partner overview" inputProps={{ maxLength: 5000 }} />
          <Field.Text name="notes" multiline minRows={2} label="Internal notes" inputProps={{ maxLength: 5000 }} />
          <Stack spacing={1}>
            <Typography variant="subtitle1">Partner contacts</Typography>
            {watchedContacts.map((contact, index) => <Card variant="outlined" key={contact.id || index} sx={{ p: 1.5 }}><Stack spacing={1.5}>
              <Stack direction="row" justifyContent="space-between" alignItems="center"><Typography variant="subtitle2">Contact {index + 1}</Typography><IconButton aria-label={`Remove contact ${index + 1}`} disabled={watchedContacts.length <= 1} onClick={() => removeContact(index)}>×</IconButton></Stack>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
                <Field.Text name={`contacts.${index}.name`} required size="small" label="Name" inputProps={{ maxLength: 160 }} />
                <Field.Text name={`contacts.${index}.role_title`} size="small" label="Role / title" inputProps={{ maxLength: 120 }} />
              </Stack>
              <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5}>
                <Field.Text name={`contacts.${index}.email`} size="small" label="Email" inputProps={{ maxLength: 254 }} />
                <Field.Text name={`contacts.${index}.phone`} size="small" label="Phone" inputProps={{ maxLength: 40 }} />
              </Stack>
              <FormControlLabel control={<Radio checked={Boolean(contact.is_primary)} onChange={() => setPrimary(index)} />} label="Primary contact" />
              <Typography variant="caption" color="text.secondary">Provide an email or phone number. Contact details are visible only to authorized partner administrators.</Typography>
            </Stack></Card>)}
            <Button type="button" variant="outlined" onClick={() => editorMethods.setValue('contacts', [...watchedContacts, { ...blankContact(), is_primary: false }])} disabled={watchedContacts.length >= 20}>Add contact</Button>
          </Stack>
          <Field.Text name="reason" required multiline minRows={2} label="Reason for this change" inputProps={{ minLength: 8, maxLength: 1000 }} />
        </Stack></DialogContent>
        <DialogActions><Button type="button" onClick={() => setEditor(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" disabled={busy || (watchedLegalName || '').trim().length < 2 || (watchedReason || '').trim().length < 8 || watchedContacts.filter((contact) => contact.is_primary).length !== 1}>{editor?.status === 'active' ? 'Save changes' : 'Save draft'}</Button></DialogActions>
      </Form>
    </Dialog>

    <Dialog open={Boolean(submitTarget)} onClose={() => !busy && setSubmitTarget(null)} fullWidth maxWidth="sm">
      <Form methods={submitMethods} onSubmit={submitForReview}>
        <DialogTitle>Submit partner for review</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Typography>{submitTarget?.display_name || submitTarget?.legal_name}</Typography>
          <Field.Text name="reason" required multiline minRows={3} label="Submission reason" inputProps={{ minLength: 8, maxLength: 1000 }} />
        </Stack></DialogContent>
        <DialogActions><Button onClick={() => setSubmitTarget(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" color={getStatusColor('in_review')} disabled={busy || (watchedSubmitReason || '').trim().length < 8}>Submit for review</Button></DialogActions>
      </Form>
    </Dialog>

    <Dialog open={Boolean(reviewTarget)} onClose={() => !busy && setReviewTarget(null)} fullWidth maxWidth="sm">
      <Form methods={reviewMethods} onSubmit={recordReviewDecision}>
        <DialogTitle>Review partner onboarding</DialogTitle>
        <DialogContent><Stack spacing={2} sx={{ pt: 1 }}>
          <Typography>{reviewTarget?.display_name || reviewTarget?.legal_name}</Typography>
          <Field.Select name="decision" label="Decision"><MenuItem value="active">Approve directory onboarding</MenuItem><MenuItem value="rejected">Return as rejected</MenuItem></Field.Select>
          <Field.Text name="reason" required multiline minRows={3} label="Decision reason" inputProps={{ minLength: 8, maxLength: 1000 }} />
        </Stack></DialogContent>
        <DialogActions><Button onClick={() => setReviewTarget(null)} disabled={busy}>Cancel</Button><Button type="submit" variant="contained" color={getStatusColor(reviewMethods.watch('decision') === 'active' ? 'active' : 'rejected')} disabled={busy || (watchedDecisionReason || '').trim().length < 8}>Record decision</Button></DialogActions>
      </Form>
    </Dialog>

    <EntityAnalyticsDrawer
      open={Boolean(analyticsTarget)}
      onClose={() => setAnalyticsTarget(null)}
      entityType="partner"
      entityId={analyticsTarget?.id}
      title={analyticsTarget?.display_name || analyticsTarget?.legal_name}
    />
  </DashboardContent>;
}
