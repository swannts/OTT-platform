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
  Typography,
} from '@mui/material';
import { Form, Field } from 'src/components/hook-form';
import { DashboardContent } from 'src/layouts/dashboard';
import { platformConfigApi } from './platformConfig.api';

const PLATFORM_CONFIG_TABS = ['feature-flags', 'translations', 'transcode-profiles', 'approval-policies'];
const FlagSchema = zod.object({
  flag_key: zod.string().trim().min(1, 'Flag Key is required.'),
  description: zod.string().optional().default(''),
  is_enabled: zod.boolean().default(false),
});
const TransSchema = zod.object({
  locale: zod.string().default('bn'),
  translation_key: zod.string().trim().min(1, 'Key is required.'),
  translation_value: zod.string().trim().min(1, 'Value is required.'),
});
const PolicySchema = zod.object({
  domain: zod.string().trim().min(1, 'Domain is required.'),
  default_sla_hours: zod.coerce.number().min(1, 'SLA Hours must be at least 1.').default(24),
  escalation_role: zod.string().optional().default(''),
  is_active: zod.boolean().default(true),
});

export function PlatformConfigPage() {
  const { value: tab, onChange: handleTabChange } = useUrlTabs('/dashboard/settings/platform', PLATFORM_CONFIG_TABS, 'feature-flags');
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');

  const flagMethods = useForm({
    resolver: zodResolver(FlagSchema),
    defaultValues: { flag_key: '', description: '', is_enabled: false },
  });
  const transMethods = useForm({
    resolver: zodResolver(TransSchema),
    defaultValues: { locale: 'bn', translation_key: '', translation_value: '' },
  });
  const policyMethods = useForm({
    resolver: zodResolver(PolicySchema),
    defaultValues: { domain: 'content', default_sla_hours: 24, escalation_role: 'platform_admin', is_active: true },
  });

  const load = useCallback(async () => {
    setError('');
    try {
      setData(await platformConfigApi.overview());
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to load platform configuration.');
    }
  }, []);

  useEffect(() => { load(); }, [load]);

  const saveFlag = flagMethods.handleSubmit(async (formData) => {
    await platformConfigApi.saveFeatureFlag(formData);
    flagMethods.reset({ flag_key: '', description: '', is_enabled: false });
    setNotice('Feature flag saved.');
    await load();
  });

  const saveTranslation = transMethods.handleSubmit(async (formData) => {
    await platformConfigApi.saveTranslation(formData);
    transMethods.reset({ locale: 'bn', translation_key: '', translation_value: '' });
    setNotice('Translation saved.');
    await load();
  });

  const savePolicy = policyMethods.handleSubmit(async (formData) => {
    await platformConfigApi.saveApprovalPolicy({
      ...formData,
      default_sla_hours: Number(formData.default_sla_hours || 24),
    });
    setNotice('Approval policy saved.');
    await load();
  });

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
                <Form methods={flagMethods} onSubmit={saveFlag}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <Field.Text name="flag_key" size="small" label="Flag Key *" fullWidth={false} />
                    <Field.Text name="description" size="small" label="Description" />
                    <Button type="submit" variant="contained">Save Flag</Button>
                  </Stack>
                </Form>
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
                <Form methods={transMethods} onSubmit={saveTranslation}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <Field.Select name="locale" size="small" label="Locale" fullWidth={false} sx={{ minWidth: 110 }}>
                      <MenuItem value="bn">Bangla (bn)</MenuItem>
                      <MenuItem value="en">English (en)</MenuItem>
                    </Field.Select>
                    <Field.Text name="translation_key" size="small" label="Key *" fullWidth={false} />
                    <Field.Text name="translation_value" size="small" label="Value *" />
                    <Button type="submit" variant="contained">Save</Button>
                  </Stack>
                </Form>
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
                <Form methods={policyMethods} onSubmit={savePolicy}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <Field.Text name="domain" size="small" label="Domain *" fullWidth={false} />
                    <Field.Text name="default_sla_hours" size="small" label="SLA Hours" type="number" fullWidth={false} />
                    <Field.Text name="escalation_role" size="small" label="Escalation Role" helperText="Active admin role name. Only members with this approval domain permission are notified." fullWidth={false} />
                    <Button type="submit" variant="contained">Save Policy</Button>
                  </Stack>
                </Form>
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
