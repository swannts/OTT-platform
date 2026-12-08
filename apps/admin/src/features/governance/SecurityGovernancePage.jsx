'use client';

import { z as zod } from 'zod';
import { useCallback, useEffect, useState } from 'react';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  MenuItem,
  Stack,
  Tab,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  Tabs,
  TextField,
  Typography,
} from '@mui/material';
import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { hasPermission } from 'src/features/rbac/permissions';
import { securityGovernanceApi } from './securityGovernance.api';

const SECURITY_GOVERNANCE_TABS = ['cases', 'temporary-permissions', 'delegations', 'sessions', 'access-reviews'];
const CaseSchema = zod.object({
  case_type: zod.string().default('fraud'),
  severity: zod.string().default('medium'),
  summary: zod.string().trim().min(5, 'Summary must be at least 5 characters.'),
});

export function SecurityGovernancePage() {
  const { user } = useAuthContext();
  const canReviewAccess = hasPermission(user, 'security.governance.approve');
  const { value: tab, onChange: handleTabChange } = useUrlTabs('/dashboard/governance/security', SECURITY_GOVERNANCE_TABS, 'cases');
  const [data, setData] = useState(null);
  const [reviewSubjects, setReviewSubjects] = useState([]);
  const [reviewSearch, setReviewSearch] = useState('');
  const [selectedReviewStaffId, setSelectedReviewStaffId] = useState('');
  const [reviewDecision, setReviewDecision] = useState('certified');
  const [reviewNotes, setReviewNotes] = useState('');
  const [reviewBusy, setReviewBusy] = useState(false);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const mfaMethods = useForm({ defaultValues: { mfa_enforced: false } });
  const caseMethods = useForm({
    resolver: zodResolver(CaseSchema),
    defaultValues: { case_type: 'fraud', severity: 'medium', summary: '' },
  });

  const loadReviewSubjects = useCallback(async () => {
    if (!canReviewAccess) return;
    try {
      const result = await securityGovernanceApi.accessReviewSubjects({ per_page: 100, search: reviewSearch.trim() || undefined });
      setReviewSubjects(result?.data || []);
      setSelectedReviewStaffId((current) => result?.data?.some((subject) => String(subject.staff_id) === current)
        ? current : String(result?.data?.[0]?.staff_id || ''));
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to load staff access for review.');
    }
  }, [canReviewAccess, reviewSearch]);

  const load = useCallback(async () => {
    setError('');
    try {
      const overview = await securityGovernanceApi.overview();
      setData(overview);
      mfaMethods.reset({ mfa_enforced: Boolean(overview?.mfa_enforced) });
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to load security governance.');
    }
  }, [mfaMethods]);

  useEffect(() => { load(); }, [load]);
  useEffect(() => {
    if (tab !== 'access-reviews' || !canReviewAccess) return undefined;
    const timeout = setTimeout(loadReviewSubjects, 250);
    return () => clearTimeout(timeout);
  }, [tab, canReviewAccess, loadReviewSubjects]);

  const openCase = caseMethods.handleSubmit(async (formData) => {
    await securityGovernanceApi.storeCase(formData);
    caseMethods.reset({ case_type: 'fraud', severity: 'medium', summary: '' });
    await load();
  });

  const submitAccessReview = async (event) => {
    event.preventDefault();
    if (!selectedReviewStaffId || reviewNotes.trim().length < 5) return;
    setReviewBusy(true);
    setError('');
    try {
      await securityGovernanceApi.recordAccessReview({
        subject_staff_id: Number(selectedReviewStaffId), decision: reviewDecision, notes: reviewNotes.trim(),
      });
      setNotice('Access review recorded with a hash-verified snapshot of the staff member’s current access.');
      setReviewNotes('');
      setReviewDecision('certified');
      await Promise.all([load(), loadReviewSubjects()]);
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to record this access review.');
    } finally {
      setReviewBusy(false);
    }
  };

  const selectedReviewSubject = reviewSubjects.find((subject) => String(subject.staff_id) === selectedReviewStaffId);

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }}>
          <Box>
            <Typography variant="h4">Security & Access Governance</Typography>
            <Typography variant="body2" color="text.secondary">
              Staff MFA policy, privileged sessions, temporary permissions, approval delegations, periodic access reviews, and fraud/security cases.
            </Typography>
          </Box>
          <Form methods={mfaMethods} onSubmit={(e) => e.preventDefault()}>
            <Field.Switch
              name="mfa_enforced"
              label="Enforce Staff MFA"
              slotProps={{
                switch: {
                  onChange: async (e) => {
                    const checked = e.target.checked;
                    mfaMethods.setValue('mfa_enforced', checked);
                    await securityGovernanceApi.updateMfaPolicy(checked);
                    setNotice('Staff MFA policy updated.');
                    await load();
                  },
                },
              }}
            />
          </Form>
        </Stack>

        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <Tabs value={tab} onChange={handleTabChange}>
          <Tab value="cases" label="Security & Fraud Cases" />
          <Tab value="temporary-permissions" label="Temporary Permissions" />
          <Tab value="delegations" label="Approval Delegations" />
          <Tab value="sessions" label="Privileged Sessions" />
          <Tab value="access-reviews" label="Access Reviews" />
        </Tabs>

        {tab === 'cases' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 2 }}>Open Security / Fraud Case</Typography>
                <Form methods={caseMethods} onSubmit={openCase}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <Field.Select name="case_type" size="small" label="Type" fullWidth={false} sx={{ minWidth: 160 }}>
                      <MenuItem value="fraud">Fraud</MenuItem>
                      <MenuItem value="account_takeover">Account Takeover</MenuItem>
                      <MenuItem value="abuse">Abuse</MenuItem>
                      <MenuItem value="payment_risk">Payment Risk</MenuItem>
                    </Field.Select>
                    <Field.Select name="severity" size="small" label="Severity" fullWidth={false} sx={{ minWidth: 130 }}>
                      <MenuItem value="low">Low</MenuItem>
                      <MenuItem value="medium">Medium</MenuItem>
                      <MenuItem value="high">High</MenuItem>
                      <MenuItem value="critical">Critical</MenuItem>
                    </Field.Select>
                    <Field.Text name="summary" size="small" label="Summary" />
                    <Button type="submit" variant="contained">Open Case</Button>
                  </Stack>
                </Form>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Type</TableCell><TableCell>Severity</TableCell><TableCell>Summary</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(data?.security_cases || []).map((c) => (
                        <TableRow key={c.id}>
                          <TableCell>{c.case_type}</TableCell>
                          <TableCell><Chip size="small" label={c.severity} /></TableCell>
                          <TableCell>{c.summary}</TableCell>
                          <TableCell><Chip size="small" label={c.status} /></TableCell>
                          <TableCell>
                            {c.status === 'open' && <Button size="small" onClick={async () => { await securityGovernanceApi.resolveCase(c.id, { status: 'resolved', resolution_note: 'Reviewed and resolved.' }); await load(); }}>Resolve</Button>}
                          </TableCell>
                        </TableRow>
                      ))}
                      {(data?.security_cases || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No security cases.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'temporary-permissions' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Staff</TableCell><TableCell>Permission</TableCell><TableCell>Expires</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.temporary_permissions || []).map((tp) => (
                      <TableRow key={tp.id}>
                        <TableCell>{tp.grantee_email || tp.grantee_id}</TableCell>
                        <TableCell>{tp.permission}</TableCell>
                        <TableCell>{tp.expires_at}</TableCell>
                        <TableCell><Chip size="small" label={tp.status} /></TableCell>
                        <TableCell>{tp.status === 'pending_approval' && <Button size="small" onClick={async () => { await securityGovernanceApi.approveTempPermission(tp.id); await load(); }}>Approve</Button>}</TableCell>
                      </TableRow>
                    ))}
                    {(data?.temporary_permissions || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No temporary permissions.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'delegations' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Delegator</TableCell><TableCell>Delegate</TableCell><TableCell>Domain</TableCell><TableCell>Expires</TableCell><TableCell>Status</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.delegations || []).map((d) => (
                      <TableRow key={d.id}>
                        <TableCell>{d.delegator_email || d.delegator_id}</TableCell>
                        <TableCell>{d.delegate_email || d.delegate_id}</TableCell>
                        <TableCell>{d.domain}</TableCell>
                        <TableCell>{d.expires_at}</TableCell>
                        <TableCell><Chip size="small" label={d.status} /></TableCell>
                      </TableRow>
                    ))}
                    {(data?.delegations || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No approval delegations.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'sessions' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Staff</TableCell><TableCell>Token Name</TableCell><TableCell>Last Used</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.active_staff_sessions || []).map((s) => (
                      <TableRow key={s.id}>
                        <TableCell>{s.email}</TableCell>
                        <TableCell>{s.name}</TableCell>
                        <TableCell>{s.last_used_at || s.created_at}</TableCell>
                        <TableCell><Button size="small" color="error" onClick={async () => { await securityGovernanceApi.revokeSession(s.id); await load(); }}>Revoke</Button></TableCell>
                      </TableRow>
                    ))}
                    {(data?.active_staff_sessions || []).length === 0 && <TableRow><TableCell colSpan={4} align="center">No active staff sessions.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'access-reviews' && (
          <Stack spacing={2}>
            {canReviewAccess && <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1 }}>Review current staff access</Typography>
                <Typography variant="body2" color="text.secondary" sx={{ mb: 2 }}>
                  Review active roles, effective permissions, temporary grants, and approval delegations. Your own account is excluded.
                </Typography>
                <Stack component="form" spacing={2} onSubmit={submitAccessReview}>
                  <TextField fullWidth label="Search staff by name or email" value={reviewSearch} onChange={(event) => setReviewSearch(event.target.value)} />
                  <TextField select fullWidth label="Staff account" value={selectedReviewStaffId} onChange={(event) => setSelectedReviewStaffId(event.target.value)}>
                    {reviewSubjects.map((subject) => <MenuItem key={subject.staff_id} value={String(subject.staff_id)}>{subject.name} · {subject.email}</MenuItem>)}
                  </TextField>
                  {selectedReviewSubject && <Card variant="outlined"><CardContent>
                    <Typography variant="subtitle2">Roles</Typography>
                    <Typography variant="body2" sx={{ mb: 1 }}>{selectedReviewSubject.roles.map((role) => role.name).join(', ') || 'No active admin roles'}</Typography>
                    <Typography variant="subtitle2">Effective permissions ({selectedReviewSubject.effective_permissions.length})</Typography>
                    <Typography variant="body2" sx={{ maxHeight: 120, overflow: 'auto', overflowWrap: 'anywhere' }}>{selectedReviewSubject.effective_permissions.join(', ') || 'None'}</Typography>
                    <Typography variant="body2" sx={{ mt: 1 }}>Temporary grants: {selectedReviewSubject.temporary_permissions.length ? selectedReviewSubject.temporary_permissions.map((grant) => `${grant.permission}${grant.department_scope ? ` (${grant.department_scope})` : ''} until ${grant.expires_at}`).join('; ') : 'None'}</Typography>
                    <Typography variant="body2">Approval delegations: {selectedReviewSubject.approval_delegations.length ? selectedReviewSubject.approval_delegations.map((delegation) => `${delegation.domain} · ${Number(delegation.delegator_id) === selectedReviewSubject.staff_id ? `delegated to #${delegation.delegate_id}` : `delegated by #${delegation.delegator_id}`} until ${delegation.expires_at}`).join('; ') : 'None'}</Typography>
                    <Typography variant="body2">MFA enrolled: {selectedReviewSubject.mfa.enrolled ? 'Yes' : 'No'} · Last verified: {selectedReviewSubject.mfa.last_verified_at || 'Never recorded'}</Typography>
                    <Typography variant="body2">Active privileged sessions: {selectedReviewSubject.privileged_sessions.length ? selectedReviewSubject.privileged_sessions.map((session) => `${session.name} · last used ${session.last_used_at || 'never'}`).join('; ') : 'None'}</Typography>
                  </CardContent></Card>}
                  {reviewDecision === 'revoke_required' && <Alert severity="warning">This flags access for correction. It does not automatically remove roles or permissions; apply the change through the staff access controls and record the follow-up separately.</Alert>}
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField select fullWidth label="Review decision" value={reviewDecision} onChange={(event) => setReviewDecision(event.target.value)}>
                      <MenuItem value="certified">Access certified</MenuItem>
                      <MenuItem value="revoke_required">Access correction required</MenuItem>
                    </TextField>
                    <TextField fullWidth multiline minRows={2} label="Review notes *" value={reviewNotes} onChange={(event) => setReviewNotes(event.target.value)} inputProps={{ minLength: 5, maxLength: 500 }} />
                    <Button type="submit" variant="contained" disabled={reviewBusy || !selectedReviewSubject || reviewNotes.trim().length < 5}>{reviewBusy ? 'Saving…' : 'Record review'}</Button>
                  </Stack>
                </Stack>
              </CardContent>
            </Card>}
            <Card>
              <CardContent>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Staff</TableCell><TableCell>Decision</TableCell><TableCell>Access snapshot</TableCell><TableCell>Notes</TableCell><TableCell>Reviewed At</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(data?.access_reviews || []).map((ar) => (
                        <TableRow key={ar.id}>
                          <TableCell>{ar.staff_email || ar.subject_staff_id}</TableCell>
                          <TableCell><Chip size="small" label={ar.decision === 'revoke_required' ? 'Correction required' : ar.decision} color={ar.decision === 'revoke_required' ? 'warning' : 'success'} /></TableCell>
                          <TableCell>{ar.snapshot_role_count ?? '—'} roles · {ar.snapshot_permission_count ?? '—'} permissions<Typography variant="caption" display="block" color="text.secondary">{ar.snapshot_hash ? `SHA-256 ${ar.snapshot_hash.slice(0, 12)}…` : 'Legacy review without snapshot'}</Typography></TableCell>
                          <TableCell>{ar.notes}</TableCell>
                          <TableCell>{ar.reviewed_at}</TableCell>
                        </TableRow>
                      ))}
                      {(data?.access_reviews || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No access reviews recorded.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}
      </Stack>
    </DashboardContent>
  );
}
