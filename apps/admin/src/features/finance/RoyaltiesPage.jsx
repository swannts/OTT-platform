'use client';

import { useCallback, useEffect, useState } from 'react';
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
import { DashboardContent } from 'src/layouts/dashboard';
import { royaltiesApi } from './royalties.api';

function formatMinor(minor, currency = 'BDT') {
  return `${(Number(minor || 0) / 100).toFixed(2)} ${currency}`;
}

const ROYALTY_TABS = ['rules', 'statements', 'disputes'];

export function RoyaltiesPage() {
  const { value: tab, onChange: handleTabChange } = useUrlTabs(ROYALTY_TABS, 'rules');
  const [rules, setRules] = useState([]);
  const [statements, setStatements] = useState([]);
  const [disputes, setDisputes] = useState([]);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const [ruleForm, setRuleForm] = useState({
    partner_id: '',
    licensing_model: 'revenue_share',
    percentage_bps: '',
    fixed_fee_minor: '0',
    minimum_guarantee_minor: '0',
    effective_from: new Date().toISOString().slice(0, 10),
  });

  const loadAll = useCallback(async () => {
    setError('');
    try {
      const [r, s, d] = await Promise.all([
        royaltiesApi.rules({ page: 1 }),
        royaltiesApi.statements({ page: 1 }),
        royaltiesApi.disputes({ page: 1 }),
      ]);
      setRules(r?.data || []);
      setStatements(s?.data || []);
      setDisputes(d?.data || []);
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to load royalty workspace.');
    }
  }, []);

  useEffect(() => { loadAll(); }, [loadAll]);

  const handleCreateRule = async () => {
    setError('');
    try {
      await royaltiesApi.storeRule({
        ...ruleForm,
        percentage_bps: ruleForm.percentage_bps === '' ? null : Number(ruleForm.percentage_bps),
        fixed_fee_minor: Number(ruleForm.fixed_fee_minor || 0),
        minimum_guarantee_minor: Number(ruleForm.minimum_guarantee_minor || 0),
        currency: 'BDT',
      });
      setNotice('Contractual royalty rule draft created.');
      await loadAll();
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Failed to create royalty rule.');
    }
  };

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Royalties & Partner Revenue Sharing</Typography>
          <Typography variant="body2" color="text.secondary">
            Contractual rule versioning, immutable calculation snapshots, adjustments, independent settlement approvals, and partner disputes.
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <Tabs value={tab} onChange={handleTabChange}>
          <Tab value="rules" label="Royalty Rules" />
          <Tab value="statements" label="Royalty Statements" />
          <Tab value="disputes" label="Partner Disputes" />
        </Tabs>

        {tab === 'rules' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 2 }}>New Contractual Royalty Rule</Typography>
                <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                  <TextField size="small" label="Partner UUID" value={ruleForm.partner_id} onChange={(e) => setRuleForm((f) => ({ ...f, partner_id: e.target.value }))} />
                  <TextField select size="small" label="Model" value={ruleForm.licensing_model} onChange={(e) => setRuleForm((f) => ({ ...f, licensing_model: e.target.value }))} sx={{ minWidth: 160 }}>
                    <MenuItem value="fixed_fee">Fixed Fee</MenuItem>
                    <MenuItem value="revenue_share">Revenue Share</MenuItem>
                    <MenuItem value="minimum_guarantee">Minimum Guarantee</MenuItem>
                  </TextField>
                  <TextField size="small" label="Share (bps)" type="number" value={ruleForm.percentage_bps} onChange={(e) => setRuleForm((f) => ({ ...f, percentage_bps: e.target.value }))} />
                  <TextField size="small" label="Fixed / MG (minor)" type="number" value={ruleForm.fixed_fee_minor} onChange={(e) => setRuleForm((f) => ({ ...f, fixed_fee_minor: e.target.value }))} />
                  <TextField size="small" label="Effective From" type="date" value={ruleForm.effective_from} onChange={(e) => setRuleForm((f) => ({ ...f, effective_from: e.target.value }))} />
                  <Button variant="contained" onClick={handleCreateRule} disabled={!ruleForm.partner_id}>Create Rule</Button>
                </Stack>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Partner</TableCell><TableCell>Version</TableCell><TableCell>Model</TableCell><TableCell>Share</TableCell><TableCell>Effective</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                    <TableBody>
                      {rules.map((r) => (
                        <TableRow key={r.id}>
                          <TableCell>{r.partner_name || r.partner_id}</TableCell>
                          <TableCell>v{r.rule_version}</TableCell>
                          <TableCell>{r.licensing_model}</TableCell>
                          <TableCell>{r.percentage_bps !== null ? `${(r.percentage_bps / 100).toFixed(2)}%` : '—'}</TableCell>
                          <TableCell>{r.effective_from}</TableCell>
                          <TableCell><Chip size="small" label={r.status} /></TableCell>
                          <TableCell>
                            {r.status === 'draft' && <Button size="small" onClick={async () => { await royaltiesApi.approveRule(r.id); await loadAll(); }}>Approve</Button>}
                            {r.status === 'approved' && <Button size="small" onClick={async () => { await royaltiesApi.generateStatement({ rule_id: r.id, period: new Date().toISOString().slice(0, 7) }); await loadAll(); }}>Generate Statement</Button>}
                          </TableCell>
                        </TableRow>
                      ))}
                      {rules.length === 0 && <TableRow><TableCell colSpan={7} align="center">No royalty rules configured.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'statements' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Partner</TableCell><TableCell>Period</TableCell><TableCell>Eligible Revenue</TableCell><TableCell>Calculated</TableCell><TableCell>Adjustments</TableCell><TableCell>Net Payable</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                  <TableBody>
                    {statements.map((s) => (
                      <TableRow key={s.id}>
                        <TableCell>{s.partner_name || s.partner_id}</TableCell>
                        <TableCell>{s.period}</TableCell>
                        <TableCell>{formatMinor(s.eligible_revenue_minor, s.currency)}</TableCell>
                        <TableCell>{formatMinor(s.calculated_royalty_minor, s.currency)}</TableCell>
                        <TableCell>{formatMinor(s.adjustments_minor, s.currency)}</TableCell>
                        <TableCell>{formatMinor(s.net_payable_minor, s.currency)}</TableCell>
                        <TableCell><Chip size="small" label={s.status} /></TableCell>
                        <TableCell>
                          {s.status === 'pending_approval' && <Button size="small" onClick={async () => { await royaltiesApi.decideStatement(s.id, { action: 'approve' }); await loadAll(); }}>Approve</Button>}
                          {s.status === 'approved' && <Button size="small" onClick={async () => { await royaltiesApi.decideStatement(s.id, { action: 'settle', settlement_reference: `SETTLE-${s.period}` }); await loadAll(); }}>Settle</Button>}
                        </TableCell>
                      </TableRow>
                    ))}
                    {statements.length === 0 && <TableRow><TableCell colSpan={8} align="center">No royalty statements generated.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'disputes' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Partner</TableCell><TableCell>Summary</TableCell><TableCell>Status</TableCell><TableCell>Created</TableCell></TableRow></TableHead>
                  <TableBody>
                    {disputes.map((d) => (
                      <TableRow key={d.id}>
                        <TableCell>{d.partner_id}</TableCell>
                        <TableCell>{d.summary}</TableCell>
                        <TableCell><Chip size="small" label={d.status} /></TableCell>
                        <TableCell>{d.created_at}</TableCell>
                      </TableRow>
                    ))}
                    {disputes.length === 0 && <TableRow><TableCell colSpan={4} align="center">No partner disputes.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}
      </Stack>
    </DashboardContent>
  );
}
