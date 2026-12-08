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
import { platformConfigApi } from './platformConfig.api';

const PLATFORM_CONFIG_TABS = ['feature-flags', 'translations', 'transcode-profiles', 'approval-policies'];

export function PlatformConfigPage() {
  const { value: tab, onChange: handleTabChange } = useUrlTabs(PLATFORM_CONFIG_TABS, 'feature-flags');
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [flagForm, setFlagForm] = useState({ flag_key: '', description: '', is_enabled: false });
  const [transForm, setTransForm] = useState({ locale: 'bn', translation_key: '', translation_value: '' });
  const [policyForm, setPolicyForm] = useState({ domain: 'content', default_sla_hours: '24', escalation_role: 'platform_admin', is_active: true });

  const load = useCallback(async () => {
    setError('');
    try {
      setData(await platformConfigApi.overview());
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to load platform configuration.');
    }
  }, []);

  useEffect(() => { load(); }, [load]);

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Platform, Media Profiles & Workflow Configuration</Typography>
          <Typography variant="body2" color="text.secondary">
            Feature flags, Bangla/English translation overrides, transcode profiles, alert thresholds, and approval routing policies.
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}
        {notice && <Alert severity="success" onClose={() => setNotice('')}>{notice}</Alert>}

        <Tabs value={tab} onChange={handleTabChange}>
          <Tab value="feature-flags" label="Feature Flags" />
          <Tab value="translations" label="Translations (EN/BN)" />
          <Tab value="transcode-profiles" label="Transcode Profiles & Alerts" />
          <Tab value="approval-policies" label="Approval Policies & Recurring Tasks" />
        </Tabs>

        {tab === 'feature-flags' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                  <TextField size="small" label="Flag Key" value={flagForm.flag_key} onChange={(e) => setFlagForm((f) => ({ ...f, flag_key: e.target.value }))} />
                  <TextField fullWidth size="small" label="Description" value={flagForm.description} onChange={(e) => setFlagForm((f) => ({ ...f, description: e.target.value }))} />
                  <Button variant="contained" disabled={!flagForm.flag_key} onClick={async () => { await platformConfigApi.saveFeatureFlag(flagForm); setFlagForm({ flag_key: '', description: '', is_enabled: false }); setNotice('Feature flag saved.'); await load(); }}>Save Flag</Button>
                </Stack>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Key</TableCell><TableCell>Description</TableCell><TableCell>State</TableCell><TableCell>Toggle</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(data?.feature_flags || []).map((f) => (
                        <TableRow key={f.id}>
                          <TableCell>{f.flag_key}</TableCell>
                          <TableCell>{f.description || '—'}</TableCell>
                          <TableCell><Chip size="small" label={f.is_enabled ? 'Enabled' : 'Disabled'} color={f.is_enabled ? 'success' : 'default'} /></TableCell>
                          <TableCell><Button size="small" onClick={async () => { await platformConfigApi.saveFeatureFlag({ flag_key: f.flag_key, description: f.description, is_enabled: !f.is_enabled }); await load(); }}>Toggle</Button></TableCell>
                        </TableRow>
                      ))}
                      {(data?.feature_flags || []).length === 0 && <TableRow><TableCell colSpan={4} align="center">No feature flags configured.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'translations' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                  <TextField select size="small" label="Locale" value={transForm.locale} onChange={(e) => setTransForm((f) => ({ ...f, locale: e.target.value }))} sx={{ minWidth: 110 }}>
                    <MenuItem value="bn">Bangla (bn)</MenuItem>
                    <MenuItem value="en">English (en)</MenuItem>
                  </TextField>
                  <TextField size="small" label="Key" value={transForm.translation_key} onChange={(e) => setTransForm((f) => ({ ...f, translation_key: e.target.value }))} />
                  <TextField fullWidth size="small" label="Value" value={transForm.translation_value} onChange={(e) => setTransForm((f) => ({ ...f, translation_value: e.target.value }))} />
                  <Button variant="contained" disabled={!transForm.translation_key || !transForm.translation_value} onClick={async () => { await platformConfigApi.saveTranslation(transForm); setTransForm({ locale: 'bn', translation_key: '', translation_value: '' }); setNotice('Translation saved.'); await load(); }}>Save</Button>
                </Stack>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Locale</TableCell><TableCell>Key</TableCell><TableCell>Value</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(data?.translations || []).map((t) => (
                        <TableRow key={t.id}><TableCell>{t.locale}</TableCell><TableCell>{t.translation_key}</TableCell><TableCell>{t.translation_value}</TableCell></TableRow>
                      ))}
                      {(data?.translations || []).length === 0 && <TableRow><TableCell colSpan={3} align="center">No translation overrides.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'transcode-profiles' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1 }}>Media Transcode Profiles</Typography>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Name</TableCell><TableCell>Codec</TableCell><TableCell>Audio Kbps</TableCell><TableCell>Heights</TableCell><TableCell>Active</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(data?.transcode_profiles || []).map((p) => (
                        <TableRow key={p.id}><TableCell>{p.name}</TableCell><TableCell>{p.video_codec}</TableCell><TableCell>{p.audio_bitrate_kbps}</TableCell><TableCell>{String(p.heights)}</TableCell><TableCell>{p.is_active ? 'Yes' : 'No'}</TableCell></TableRow>
                      ))}
                      {(data?.transcode_profiles || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No custom transcode profiles.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1 }}>Playback Sessions by Platform</Typography>
                <Stack direction="row" spacing={1} flexWrap="wrap">
                  {(data?.playback_by_platform || []).map((p) => (
                    <Chip key={p.platform} label={`${p.platform}: ${p.session_count}`} />
                  ))}
                </Stack>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'approval-policies' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 2 }}>Approval Routing & SLA Policy</Typography>
                <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                  <TextField size="small" label="Domain" value={policyForm.domain} onChange={(e) => setPolicyForm((f) => ({ ...f, domain: e.target.value }))} />
                  <TextField size="small" label="SLA Hours" type="number" value={policyForm.default_sla_hours} onChange={(e) => setPolicyForm((f) => ({ ...f, default_sla_hours: e.target.value }))} />
                  <TextField size="small" label="Escalation Role" value={policyForm.escalation_role} onChange={(e) => setPolicyForm((f) => ({ ...f, escalation_role: e.target.value }))} />
                  <Button variant="contained" onClick={async () => { await platformConfigApi.saveApprovalPolicy({ ...policyForm, default_sla_hours: Number(policyForm.default_sla_hours || 24) }); setNotice('Approval policy saved.'); await load(); }}>Save Policy</Button>
                </Stack>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>Domain</TableCell><TableCell>SLA Hours</TableCell><TableCell>Escalation Role</TableCell><TableCell>Active</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(data?.approval_policies || []).map((p) => (
                        <TableRow key={p.id}><TableCell>{p.domain}</TableCell><TableCell>{p.default_sla_hours}h</TableCell><TableCell>{p.escalation_role || '—'}</TableCell><TableCell>{p.is_active ? 'Yes' : 'No'}</TableCell></TableRow>
                      ))}
                      {(data?.approval_policies || []).length === 0 && <TableRow><TableCell colSpan={4} align="center">No approval routing policies configured.</TableCell></TableRow>}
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
