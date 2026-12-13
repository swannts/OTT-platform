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
import { StatusChip, ActionButton } from 'src/components/status';
import { DashboardContent } from 'src/layouts/dashboard';
import { useAppDispatch, useAppSelector } from 'src/store/hooks';
import {
  fetchPlatformConfigOverview,
  saveApprovalPolicy,
  saveFeatureFlag,
  savePlatformSettings,
  saveTranslation,
  selectSettings,
} from 'src/store/slices/settingsSlice';
import { RowActionsMenu } from 'src/components/row-actions-menu';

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
  const dispatch = useAppDispatch();
  const { data, error: fetchError } = useAppSelector((state) => selectSettings(state).platformConfigOverview);
  const { value: tab, onChange: handleTabChange } = useUrlTabs('/dashboard/settings/platform', PLATFORM_CONFIG_TABS, 'feature-flags');
  const [actionError, setActionError] = useState('');
  const [notice, setNotice] = useState('');
  const error = actionError || fetchError;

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

  const load = useCallback(() => dispatch(fetchPlatformConfigOverview()), [dispatch]);

  useEffect(() => { load(); }, [load]);

  const saveFlag = flagMethods.handleSubmit(async (formData) => {
    await dispatch(saveFeatureFlag(formData)).unwrap();
    flagMethods.reset({ flag_key: '', description: '', is_enabled: false });
    setNotice('Feature flag saved.');
    await load();
  });

  const saveTranslationHandler = transMethods.handleSubmit(async (formData) => {
    await dispatch(saveTranslation(formData)).unwrap();
    transMethods.reset({ locale: 'bn', translation_key: '', translation_value: '' });
    setNotice('Translation saved.');
    await load();
  });

  const savePolicy = policyMethods.handleSubmit(async (formData) => {
    await dispatch(saveApprovalPolicy({
      ...formData,
      default_sla_hours: Number(formData.default_sla_hours || 24),
    })).unwrap();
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
          <Tab value="platform-branding" label="Branding & App Config" />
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
                    {tab === 'platform-branding' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 2 }}>Branding, SEO, Currency & Client App Configuration</Typography>
              <Box
                component="form"
                onSubmit={async (e) => {
                  e.preventDefault();
                  const fd = new FormData(e.currentTarget);
                  const keys = [
                    'seo_title', 'seo_description', 'maintenance_mode', 'maintenance_message',
                    'invoice_prefix', 'invoice_footer', 'mobile_min_version', 'tv_min_version',
                    'branding_logo_url', 'branding_favicon_url', 'branding_primary_color',
                    'default_currency', 'mobile_app_store_url', 'tv_app_store_url', 'support_email',
                  ];
                  const settings = {};
                  keys.forEach((k) => { settings[k] = String(fd.get(k) ?? ''); });
                  try {
                    await dispatch(savePlatformSettings({ settings, reason: String(fd.get('reason') || 'Platform config update') })).unwrap();
                    setNotice('Platform branding and app settings updated.');
                    await load();
                  } catch (err) {
                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to update platform settings.');
                  }
                }}
              >
                <Stack spacing={1.5}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="branding_logo_url" size="small" label="Branding Logo URL" defaultValue={data?.platform_settings?.branding_logo_url || ''} fullWidth />
                    <TextField name="branding_favicon_url" size="small" label="Favicon URL" defaultValue={data?.platform_settings?.branding_favicon_url || ''} fullWidth />
                    <TextField name="branding_primary_color" size="small" label="Primary Color (Hex)" defaultValue={data?.platform_settings?.branding_primary_color || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="seo_title" size="small" label="Global SEO Title" defaultValue={data?.platform_settings?.seo_title || ''} fullWidth />
                    <TextField name="seo_description" size="small" label="Global SEO Description" defaultValue={data?.platform_settings?.seo_description || ''} fullWidth />
                    <TextField name="default_currency" size="small" label="Default Currency" defaultValue={data?.platform_settings?.default_currency || 'BDT'} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_min_version" size="small" label="Mobile Min Version" defaultValue={data?.platform_settings?.mobile_min_version || ''} fullWidth />
                    <TextField name="tv_min_version" size="small" label="TV Min Version" defaultValue={data?.platform_settings?.tv_min_version || ''} fullWidth />
                    <TextField name="support_email" size="small" label="Support Email" defaultValue={data?.platform_settings?.support_email || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_app_store_url" size="small" label="Mobile Store URL" defaultValue={data?.platform_settings?.mobile_app_store_url || ''} fullWidth />
                    <TextField name="tv_app_store_url" size="small" label="TV Store URL" defaultValue={data?.platform_settings?.tv_app_store_url || ''} fullWidth />
                    <TextField name="invoice_prefix" size="small" label="Invoice Prefix" defaultValue={data?.platform_settings?.invoice_prefix || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="maintenance_mode" size="small" label="Maintenance Mode (0/1)" defaultValue={data?.platform_settings?.maintenance_mode || '0'} fullWidth />
                    <TextField name="maintenance_message" size="small" label="Maintenance Message" defaultValue={data?.platform_settings?.maintenance_message || ''} fullWidth />
                    <TextField name="invoice_footer" size="small" label="Invoice Footer" defaultValue={data?.platform_settings?.invoice_footer || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="reason" size="small" label="Change Reason *" required fullWidth />
                    <Button type="submit" variant="contained">Save Platform Settings</Button>
                  </Stack>
                </Stack>
              </Box>
            </CardContent>
          </Card>
        )}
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
                          <TableCell><StatusChip status={f.is_enabled ? 'enabled' : 'disabled'} /></TableCell>
                          <TableCell><RowActionsMenu><ActionButton action={f.is_enabled ? 'disable' : 'enable'} onClick={async () => { await dispatch(saveFeatureFlag({ flag_key: f.flag_key, description: f.description, is_enabled: !f.is_enabled })).unwrap(); await load(); }}>Toggle</ActionButton></RowActionsMenu></TableCell>
                        </TableRow>
                      ))}
                      {(data?.feature_flags || []).length === 0 && <TableRow><TableCell colSpan={4} align="center">No feature flags configured.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
            {tab === 'platform-branding' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 2 }}>Branding, SEO, Currency & Client App Configuration</Typography>
              <Box
                component="form"
                onSubmit={async (e) => {
                  e.preventDefault();
                  const fd = new FormData(e.currentTarget);
                  const keys = [
                    'seo_title', 'seo_description', 'maintenance_mode', 'maintenance_message',
                    'invoice_prefix', 'invoice_footer', 'mobile_min_version', 'tv_min_version',
                    'branding_logo_url', 'branding_favicon_url', 'branding_primary_color',
                    'default_currency', 'mobile_app_store_url', 'tv_app_store_url', 'support_email',
                  ];
                  const settings = {};
                  keys.forEach((k) => { settings[k] = String(fd.get(k) ?? ''); });
                  try {
                    await dispatch(savePlatformSettings({ settings, reason: String(fd.get('reason') || 'Platform config update') })).unwrap();
                    setNotice('Platform branding and app settings updated.');
                    await load();
                  } catch (err) {
                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to update platform settings.');
                  }
                }}
              >
                <Stack spacing={1.5}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="branding_logo_url" size="small" label="Branding Logo URL" defaultValue={data?.platform_settings?.branding_logo_url || ''} fullWidth />
                    <TextField name="branding_favicon_url" size="small" label="Favicon URL" defaultValue={data?.platform_settings?.branding_favicon_url || ''} fullWidth />
                    <TextField name="branding_primary_color" size="small" label="Primary Color (Hex)" defaultValue={data?.platform_settings?.branding_primary_color || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="seo_title" size="small" label="Global SEO Title" defaultValue={data?.platform_settings?.seo_title || ''} fullWidth />
                    <TextField name="seo_description" size="small" label="Global SEO Description" defaultValue={data?.platform_settings?.seo_description || ''} fullWidth />
                    <TextField name="default_currency" size="small" label="Default Currency" defaultValue={data?.platform_settings?.default_currency || 'BDT'} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_min_version" size="small" label="Mobile Min Version" defaultValue={data?.platform_settings?.mobile_min_version || ''} fullWidth />
                    <TextField name="tv_min_version" size="small" label="TV Min Version" defaultValue={data?.platform_settings?.tv_min_version || ''} fullWidth />
                    <TextField name="support_email" size="small" label="Support Email" defaultValue={data?.platform_settings?.support_email || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_app_store_url" size="small" label="Mobile Store URL" defaultValue={data?.platform_settings?.mobile_app_store_url || ''} fullWidth />
                    <TextField name="tv_app_store_url" size="small" label="TV Store URL" defaultValue={data?.platform_settings?.tv_app_store_url || ''} fullWidth />
                    <TextField name="invoice_prefix" size="small" label="Invoice Prefix" defaultValue={data?.platform_settings?.invoice_prefix || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="maintenance_mode" size="small" label="Maintenance Mode (0/1)" defaultValue={data?.platform_settings?.maintenance_mode || '0'} fullWidth />
                    <TextField name="maintenance_message" size="small" label="Maintenance Message" defaultValue={data?.platform_settings?.maintenance_message || ''} fullWidth />
                    <TextField name="invoice_footer" size="small" label="Invoice Footer" defaultValue={data?.platform_settings?.invoice_footer || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="reason" size="small" label="Change Reason *" required fullWidth />
                    <Button type="submit" variant="contained">Save Platform Settings</Button>
                  </Stack>
                </Stack>
              </Box>
            </CardContent>
          </Card>
        )}
      </Stack>
        )}

        {tab === 'translations' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Form methods={transMethods} onSubmit={saveTranslationHandler}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <Field.Select name="locale" size="small" label="Locale" fullWidth={false} sx={{ minWidth: 110 }}>
                      <MenuItem value="bn">Bangla (bn)</MenuItem>
                      <MenuItem value="en">English (en)</MenuItem>
                    </Field.Select>
                    <Field.Text name="translation_key" size="small" label="Key *" fullWidth={false} />
                    <Field.Text name="translation_value" size="small" label="Value *" />
                    <Button type="submit" variant="contained">Save</Button>
                    {tab === 'platform-branding' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 2 }}>Branding, SEO, Currency & Client App Configuration</Typography>
              <Box
                component="form"
                onSubmit={async (e) => {
                  e.preventDefault();
                  const fd = new FormData(e.currentTarget);
                  const keys = [
                    'seo_title', 'seo_description', 'maintenance_mode', 'maintenance_message',
                    'invoice_prefix', 'invoice_footer', 'mobile_min_version', 'tv_min_version',
                    'branding_logo_url', 'branding_favicon_url', 'branding_primary_color',
                    'default_currency', 'mobile_app_store_url', 'tv_app_store_url', 'support_email',
                  ];
                  const settings = {};
                  keys.forEach((k) => { settings[k] = String(fd.get(k) ?? ''); });
                  try {
                    await dispatch(savePlatformSettings({ settings, reason: String(fd.get('reason') || 'Platform config update') })).unwrap();
                    setNotice('Platform branding and app settings updated.');
                    await load();
                  } catch (err) {
                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to update platform settings.');
                  }
                }}
              >
                <Stack spacing={1.5}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="branding_logo_url" size="small" label="Branding Logo URL" defaultValue={data?.platform_settings?.branding_logo_url || ''} fullWidth />
                    <TextField name="branding_favicon_url" size="small" label="Favicon URL" defaultValue={data?.platform_settings?.branding_favicon_url || ''} fullWidth />
                    <TextField name="branding_primary_color" size="small" label="Primary Color (Hex)" defaultValue={data?.platform_settings?.branding_primary_color || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="seo_title" size="small" label="Global SEO Title" defaultValue={data?.platform_settings?.seo_title || ''} fullWidth />
                    <TextField name="seo_description" size="small" label="Global SEO Description" defaultValue={data?.platform_settings?.seo_description || ''} fullWidth />
                    <TextField name="default_currency" size="small" label="Default Currency" defaultValue={data?.platform_settings?.default_currency || 'BDT'} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_min_version" size="small" label="Mobile Min Version" defaultValue={data?.platform_settings?.mobile_min_version || ''} fullWidth />
                    <TextField name="tv_min_version" size="small" label="TV Min Version" defaultValue={data?.platform_settings?.tv_min_version || ''} fullWidth />
                    <TextField name="support_email" size="small" label="Support Email" defaultValue={data?.platform_settings?.support_email || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_app_store_url" size="small" label="Mobile Store URL" defaultValue={data?.platform_settings?.mobile_app_store_url || ''} fullWidth />
                    <TextField name="tv_app_store_url" size="small" label="TV Store URL" defaultValue={data?.platform_settings?.tv_app_store_url || ''} fullWidth />
                    <TextField name="invoice_prefix" size="small" label="Invoice Prefix" defaultValue={data?.platform_settings?.invoice_prefix || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="maintenance_mode" size="small" label="Maintenance Mode (0/1)" defaultValue={data?.platform_settings?.maintenance_mode || '0'} fullWidth />
                    <TextField name="maintenance_message" size="small" label="Maintenance Message" defaultValue={data?.platform_settings?.maintenance_message || ''} fullWidth />
                    <TextField name="invoice_footer" size="small" label="Invoice Footer" defaultValue={data?.platform_settings?.invoice_footer || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="reason" size="small" label="Change Reason *" required fullWidth />
                    <Button type="submit" variant="contained">Save Platform Settings</Button>
                  </Stack>
                </Stack>
              </Box>
            </CardContent>
          </Card>
        )}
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
            {tab === 'platform-branding' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 2 }}>Branding, SEO, Currency & Client App Configuration</Typography>
              <Box
                component="form"
                onSubmit={async (e) => {
                  e.preventDefault();
                  const fd = new FormData(e.currentTarget);
                  const keys = [
                    'seo_title', 'seo_description', 'maintenance_mode', 'maintenance_message',
                    'invoice_prefix', 'invoice_footer', 'mobile_min_version', 'tv_min_version',
                    'branding_logo_url', 'branding_favicon_url', 'branding_primary_color',
                    'default_currency', 'mobile_app_store_url', 'tv_app_store_url', 'support_email',
                  ];
                  const settings = {};
                  keys.forEach((k) => { settings[k] = String(fd.get(k) ?? ''); });
                  try {
                    await dispatch(savePlatformSettings({ settings, reason: String(fd.get('reason') || 'Platform config update') })).unwrap();
                    setNotice('Platform branding and app settings updated.');
                    await load();
                  } catch (err) {
                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to update platform settings.');
                  }
                }}
              >
                <Stack spacing={1.5}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="branding_logo_url" size="small" label="Branding Logo URL" defaultValue={data?.platform_settings?.branding_logo_url || ''} fullWidth />
                    <TextField name="branding_favicon_url" size="small" label="Favicon URL" defaultValue={data?.platform_settings?.branding_favicon_url || ''} fullWidth />
                    <TextField name="branding_primary_color" size="small" label="Primary Color (Hex)" defaultValue={data?.platform_settings?.branding_primary_color || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="seo_title" size="small" label="Global SEO Title" defaultValue={data?.platform_settings?.seo_title || ''} fullWidth />
                    <TextField name="seo_description" size="small" label="Global SEO Description" defaultValue={data?.platform_settings?.seo_description || ''} fullWidth />
                    <TextField name="default_currency" size="small" label="Default Currency" defaultValue={data?.platform_settings?.default_currency || 'BDT'} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_min_version" size="small" label="Mobile Min Version" defaultValue={data?.platform_settings?.mobile_min_version || ''} fullWidth />
                    <TextField name="tv_min_version" size="small" label="TV Min Version" defaultValue={data?.platform_settings?.tv_min_version || ''} fullWidth />
                    <TextField name="support_email" size="small" label="Support Email" defaultValue={data?.platform_settings?.support_email || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_app_store_url" size="small" label="Mobile Store URL" defaultValue={data?.platform_settings?.mobile_app_store_url || ''} fullWidth />
                    <TextField name="tv_app_store_url" size="small" label="TV Store URL" defaultValue={data?.platform_settings?.tv_app_store_url || ''} fullWidth />
                    <TextField name="invoice_prefix" size="small" label="Invoice Prefix" defaultValue={data?.platform_settings?.invoice_prefix || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="maintenance_mode" size="small" label="Maintenance Mode (0/1)" defaultValue={data?.platform_settings?.maintenance_mode || '0'} fullWidth />
                    <TextField name="maintenance_message" size="small" label="Maintenance Message" defaultValue={data?.platform_settings?.maintenance_message || ''} fullWidth />
                    <TextField name="invoice_footer" size="small" label="Invoice Footer" defaultValue={data?.platform_settings?.invoice_footer || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="reason" size="small" label="Change Reason *" required fullWidth />
                    <Button type="submit" variant="contained">Save Platform Settings</Button>
                  </Stack>
                </Stack>
              </Box>
            </CardContent>
          </Card>
        )}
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
                  {tab === 'platform-branding' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 2 }}>Branding, SEO, Currency & Client App Configuration</Typography>
              <Box
                component="form"
                onSubmit={async (e) => {
                  e.preventDefault();
                  const fd = new FormData(e.currentTarget);
                  const keys = [
                    'seo_title', 'seo_description', 'maintenance_mode', 'maintenance_message',
                    'invoice_prefix', 'invoice_footer', 'mobile_min_version', 'tv_min_version',
                    'branding_logo_url', 'branding_favicon_url', 'branding_primary_color',
                    'default_currency', 'mobile_app_store_url', 'tv_app_store_url', 'support_email',
                  ];
                  const settings = {};
                  keys.forEach((k) => { settings[k] = String(fd.get(k) ?? ''); });
                  try {
                    await dispatch(savePlatformSettings({ settings, reason: String(fd.get('reason') || 'Platform config update') })).unwrap();
                    setNotice('Platform branding and app settings updated.');
                    await load();
                  } catch (err) {
                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to update platform settings.');
                  }
                }}
              >
                <Stack spacing={1.5}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="branding_logo_url" size="small" label="Branding Logo URL" defaultValue={data?.platform_settings?.branding_logo_url || ''} fullWidth />
                    <TextField name="branding_favicon_url" size="small" label="Favicon URL" defaultValue={data?.platform_settings?.branding_favicon_url || ''} fullWidth />
                    <TextField name="branding_primary_color" size="small" label="Primary Color (Hex)" defaultValue={data?.platform_settings?.branding_primary_color || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="seo_title" size="small" label="Global SEO Title" defaultValue={data?.platform_settings?.seo_title || ''} fullWidth />
                    <TextField name="seo_description" size="small" label="Global SEO Description" defaultValue={data?.platform_settings?.seo_description || ''} fullWidth />
                    <TextField name="default_currency" size="small" label="Default Currency" defaultValue={data?.platform_settings?.default_currency || 'BDT'} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_min_version" size="small" label="Mobile Min Version" defaultValue={data?.platform_settings?.mobile_min_version || ''} fullWidth />
                    <TextField name="tv_min_version" size="small" label="TV Min Version" defaultValue={data?.platform_settings?.tv_min_version || ''} fullWidth />
                    <TextField name="support_email" size="small" label="Support Email" defaultValue={data?.platform_settings?.support_email || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_app_store_url" size="small" label="Mobile Store URL" defaultValue={data?.platform_settings?.mobile_app_store_url || ''} fullWidth />
                    <TextField name="tv_app_store_url" size="small" label="TV Store URL" defaultValue={data?.platform_settings?.tv_app_store_url || ''} fullWidth />
                    <TextField name="invoice_prefix" size="small" label="Invoice Prefix" defaultValue={data?.platform_settings?.invoice_prefix || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="maintenance_mode" size="small" label="Maintenance Mode (0/1)" defaultValue={data?.platform_settings?.maintenance_mode || '0'} fullWidth />
                    <TextField name="maintenance_message" size="small" label="Maintenance Message" defaultValue={data?.platform_settings?.maintenance_message || ''} fullWidth />
                    <TextField name="invoice_footer" size="small" label="Invoice Footer" defaultValue={data?.platform_settings?.invoice_footer || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="reason" size="small" label="Change Reason *" required fullWidth />
                    <Button type="submit" variant="contained">Save Platform Settings</Button>
                  </Stack>
                </Stack>
              </Box>
            </CardContent>
          </Card>
        )}
      </Stack>
              </CardContent>
            </Card>
            {tab === 'platform-branding' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 2 }}>Branding, SEO, Currency & Client App Configuration</Typography>
              <Box
                component="form"
                onSubmit={async (e) => {
                  e.preventDefault();
                  const fd = new FormData(e.currentTarget);
                  const keys = [
                    'seo_title', 'seo_description', 'maintenance_mode', 'maintenance_message',
                    'invoice_prefix', 'invoice_footer', 'mobile_min_version', 'tv_min_version',
                    'branding_logo_url', 'branding_favicon_url', 'branding_primary_color',
                    'default_currency', 'mobile_app_store_url', 'tv_app_store_url', 'support_email',
                  ];
                  const settings = {};
                  keys.forEach((k) => { settings[k] = String(fd.get(k) ?? ''); });
                  try {
                    await dispatch(savePlatformSettings({ settings, reason: String(fd.get('reason') || 'Platform config update') })).unwrap();
                    setNotice('Platform branding and app settings updated.');
                    await load();
                  } catch (err) {
                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to update platform settings.');
                  }
                }}
              >
                <Stack spacing={1.5}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="branding_logo_url" size="small" label="Branding Logo URL" defaultValue={data?.platform_settings?.branding_logo_url || ''} fullWidth />
                    <TextField name="branding_favicon_url" size="small" label="Favicon URL" defaultValue={data?.platform_settings?.branding_favicon_url || ''} fullWidth />
                    <TextField name="branding_primary_color" size="small" label="Primary Color (Hex)" defaultValue={data?.platform_settings?.branding_primary_color || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="seo_title" size="small" label="Global SEO Title" defaultValue={data?.platform_settings?.seo_title || ''} fullWidth />
                    <TextField name="seo_description" size="small" label="Global SEO Description" defaultValue={data?.platform_settings?.seo_description || ''} fullWidth />
                    <TextField name="default_currency" size="small" label="Default Currency" defaultValue={data?.platform_settings?.default_currency || 'BDT'} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_min_version" size="small" label="Mobile Min Version" defaultValue={data?.platform_settings?.mobile_min_version || ''} fullWidth />
                    <TextField name="tv_min_version" size="small" label="TV Min Version" defaultValue={data?.platform_settings?.tv_min_version || ''} fullWidth />
                    <TextField name="support_email" size="small" label="Support Email" defaultValue={data?.platform_settings?.support_email || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_app_store_url" size="small" label="Mobile Store URL" defaultValue={data?.platform_settings?.mobile_app_store_url || ''} fullWidth />
                    <TextField name="tv_app_store_url" size="small" label="TV Store URL" defaultValue={data?.platform_settings?.tv_app_store_url || ''} fullWidth />
                    <TextField name="invoice_prefix" size="small" label="Invoice Prefix" defaultValue={data?.platform_settings?.invoice_prefix || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="maintenance_mode" size="small" label="Maintenance Mode (0/1)" defaultValue={data?.platform_settings?.maintenance_mode || '0'} fullWidth />
                    <TextField name="maintenance_message" size="small" label="Maintenance Message" defaultValue={data?.platform_settings?.maintenance_message || ''} fullWidth />
                    <TextField name="invoice_footer" size="small" label="Invoice Footer" defaultValue={data?.platform_settings?.invoice_footer || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="reason" size="small" label="Change Reason *" required fullWidth />
                    <Button type="submit" variant="contained">Save Platform Settings</Button>
                  </Stack>
                </Stack>
              </Box>
            </CardContent>
          </Card>
        )}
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
                    {tab === 'platform-branding' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 2 }}>Branding, SEO, Currency & Client App Configuration</Typography>
              <Box
                component="form"
                onSubmit={async (e) => {
                  e.preventDefault();
                  const fd = new FormData(e.currentTarget);
                  const keys = [
                    'seo_title', 'seo_description', 'maintenance_mode', 'maintenance_message',
                    'invoice_prefix', 'invoice_footer', 'mobile_min_version', 'tv_min_version',
                    'branding_logo_url', 'branding_favicon_url', 'branding_primary_color',
                    'default_currency', 'mobile_app_store_url', 'tv_app_store_url', 'support_email',
                  ];
                  const settings = {};
                  keys.forEach((k) => { settings[k] = String(fd.get(k) ?? ''); });
                  try {
                    await dispatch(savePlatformSettings({ settings, reason: String(fd.get('reason') || 'Platform config update') })).unwrap();
                    setNotice('Platform branding and app settings updated.');
                    await load();
                  } catch (err) {
                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to update platform settings.');
                  }
                }}
              >
                <Stack spacing={1.5}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="branding_logo_url" size="small" label="Branding Logo URL" defaultValue={data?.platform_settings?.branding_logo_url || ''} fullWidth />
                    <TextField name="branding_favicon_url" size="small" label="Favicon URL" defaultValue={data?.platform_settings?.branding_favicon_url || ''} fullWidth />
                    <TextField name="branding_primary_color" size="small" label="Primary Color (Hex)" defaultValue={data?.platform_settings?.branding_primary_color || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="seo_title" size="small" label="Global SEO Title" defaultValue={data?.platform_settings?.seo_title || ''} fullWidth />
                    <TextField name="seo_description" size="small" label="Global SEO Description" defaultValue={data?.platform_settings?.seo_description || ''} fullWidth />
                    <TextField name="default_currency" size="small" label="Default Currency" defaultValue={data?.platform_settings?.default_currency || 'BDT'} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_min_version" size="small" label="Mobile Min Version" defaultValue={data?.platform_settings?.mobile_min_version || ''} fullWidth />
                    <TextField name="tv_min_version" size="small" label="TV Min Version" defaultValue={data?.platform_settings?.tv_min_version || ''} fullWidth />
                    <TextField name="support_email" size="small" label="Support Email" defaultValue={data?.platform_settings?.support_email || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_app_store_url" size="small" label="Mobile Store URL" defaultValue={data?.platform_settings?.mobile_app_store_url || ''} fullWidth />
                    <TextField name="tv_app_store_url" size="small" label="TV Store URL" defaultValue={data?.platform_settings?.tv_app_store_url || ''} fullWidth />
                    <TextField name="invoice_prefix" size="small" label="Invoice Prefix" defaultValue={data?.platform_settings?.invoice_prefix || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="maintenance_mode" size="small" label="Maintenance Mode (0/1)" defaultValue={data?.platform_settings?.maintenance_mode || '0'} fullWidth />
                    <TextField name="maintenance_message" size="small" label="Maintenance Message" defaultValue={data?.platform_settings?.maintenance_message || ''} fullWidth />
                    <TextField name="invoice_footer" size="small" label="Invoice Footer" defaultValue={data?.platform_settings?.invoice_footer || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="reason" size="small" label="Change Reason *" required fullWidth />
                    <Button type="submit" variant="contained">Save Platform Settings</Button>
                  </Stack>
                </Stack>
              </Box>
            </CardContent>
          </Card>
        )}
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
            {tab === 'platform-branding' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 2 }}>Branding, SEO, Currency & Client App Configuration</Typography>
              <Box
                component="form"
                onSubmit={async (e) => {
                  e.preventDefault();
                  const fd = new FormData(e.currentTarget);
                  const keys = [
                    'seo_title', 'seo_description', 'maintenance_mode', 'maintenance_message',
                    'invoice_prefix', 'invoice_footer', 'mobile_min_version', 'tv_min_version',
                    'branding_logo_url', 'branding_favicon_url', 'branding_primary_color',
                    'default_currency', 'mobile_app_store_url', 'tv_app_store_url', 'support_email',
                  ];
                  const settings = {};
                  keys.forEach((k) => { settings[k] = String(fd.get(k) ?? ''); });
                  try {
                    await dispatch(savePlatformSettings({ settings, reason: String(fd.get('reason') || 'Platform config update') })).unwrap();
                    setNotice('Platform branding and app settings updated.');
                    await load();
                  } catch (err) {
                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to update platform settings.');
                  }
                }}
              >
                <Stack spacing={1.5}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="branding_logo_url" size="small" label="Branding Logo URL" defaultValue={data?.platform_settings?.branding_logo_url || ''} fullWidth />
                    <TextField name="branding_favicon_url" size="small" label="Favicon URL" defaultValue={data?.platform_settings?.branding_favicon_url || ''} fullWidth />
                    <TextField name="branding_primary_color" size="small" label="Primary Color (Hex)" defaultValue={data?.platform_settings?.branding_primary_color || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="seo_title" size="small" label="Global SEO Title" defaultValue={data?.platform_settings?.seo_title || ''} fullWidth />
                    <TextField name="seo_description" size="small" label="Global SEO Description" defaultValue={data?.platform_settings?.seo_description || ''} fullWidth />
                    <TextField name="default_currency" size="small" label="Default Currency" defaultValue={data?.platform_settings?.default_currency || 'BDT'} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_min_version" size="small" label="Mobile Min Version" defaultValue={data?.platform_settings?.mobile_min_version || ''} fullWidth />
                    <TextField name="tv_min_version" size="small" label="TV Min Version" defaultValue={data?.platform_settings?.tv_min_version || ''} fullWidth />
                    <TextField name="support_email" size="small" label="Support Email" defaultValue={data?.platform_settings?.support_email || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_app_store_url" size="small" label="Mobile Store URL" defaultValue={data?.platform_settings?.mobile_app_store_url || ''} fullWidth />
                    <TextField name="tv_app_store_url" size="small" label="TV Store URL" defaultValue={data?.platform_settings?.tv_app_store_url || ''} fullWidth />
                    <TextField name="invoice_prefix" size="small" label="Invoice Prefix" defaultValue={data?.platform_settings?.invoice_prefix || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="maintenance_mode" size="small" label="Maintenance Mode (0/1)" defaultValue={data?.platform_settings?.maintenance_mode || '0'} fullWidth />
                    <TextField name="maintenance_message" size="small" label="Maintenance Message" defaultValue={data?.platform_settings?.maintenance_message || ''} fullWidth />
                    <TextField name="invoice_footer" size="small" label="Invoice Footer" defaultValue={data?.platform_settings?.invoice_footer || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="reason" size="small" label="Change Reason *" required fullWidth />
                    <Button type="submit" variant="contained">Save Platform Settings</Button>
                  </Stack>
                </Stack>
              </Box>
            </CardContent>
          </Card>
        )}
      </Stack>
        )}
        {tab === 'platform-branding' && (
          <Card>
            <CardContent>
              <Typography variant="h6" sx={{ mb: 2 }}>Branding, SEO, Currency & Client App Configuration</Typography>
              <Box
                component="form"
                onSubmit={async (e) => {
                  e.preventDefault();
                  const fd = new FormData(e.currentTarget);
                  const keys = [
                    'seo_title', 'seo_description', 'maintenance_mode', 'maintenance_message',
                    'invoice_prefix', 'invoice_footer', 'mobile_min_version', 'tv_min_version',
                    'branding_logo_url', 'branding_favicon_url', 'branding_primary_color',
                    'default_currency', 'mobile_app_store_url', 'tv_app_store_url', 'support_email',
                  ];
                  const settings = {};
                  keys.forEach((k) => { settings[k] = String(fd.get(k) ?? ''); });
                  try {
                    await dispatch(savePlatformSettings({ settings, reason: String(fd.get('reason') || 'Platform config update') })).unwrap();
                    setNotice('Platform branding and app settings updated.');
                    await load();
                  } catch (err) {
                    setActionError(typeof err === 'string' ? err : err?.response?.data?.message || err?.message || 'Failed to update platform settings.');
                  }
                }}
              >
                <Stack spacing={1.5}>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="branding_logo_url" size="small" label="Branding Logo URL" defaultValue={data?.platform_settings?.branding_logo_url || ''} fullWidth />
                    <TextField name="branding_favicon_url" size="small" label="Favicon URL" defaultValue={data?.platform_settings?.branding_favicon_url || ''} fullWidth />
                    <TextField name="branding_primary_color" size="small" label="Primary Color (Hex)" defaultValue={data?.platform_settings?.branding_primary_color || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="seo_title" size="small" label="Global SEO Title" defaultValue={data?.platform_settings?.seo_title || ''} fullWidth />
                    <TextField name="seo_description" size="small" label="Global SEO Description" defaultValue={data?.platform_settings?.seo_description || ''} fullWidth />
                    <TextField name="default_currency" size="small" label="Default Currency" defaultValue={data?.platform_settings?.default_currency || 'BDT'} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_min_version" size="small" label="Mobile Min Version" defaultValue={data?.platform_settings?.mobile_min_version || ''} fullWidth />
                    <TextField name="tv_min_version" size="small" label="TV Min Version" defaultValue={data?.platform_settings?.tv_min_version || ''} fullWidth />
                    <TextField name="support_email" size="small" label="Support Email" defaultValue={data?.platform_settings?.support_email || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="mobile_app_store_url" size="small" label="Mobile Store URL" defaultValue={data?.platform_settings?.mobile_app_store_url || ''} fullWidth />
                    <TextField name="tv_app_store_url" size="small" label="TV Store URL" defaultValue={data?.platform_settings?.tv_app_store_url || ''} fullWidth />
                    <TextField name="invoice_prefix" size="small" label="Invoice Prefix" defaultValue={data?.platform_settings?.invoice_prefix || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="maintenance_mode" size="small" label="Maintenance Mode (0/1)" defaultValue={data?.platform_settings?.maintenance_mode || '0'} fullWidth />
                    <TextField name="maintenance_message" size="small" label="Maintenance Message" defaultValue={data?.platform_settings?.maintenance_message || ''} fullWidth />
                    <TextField name="invoice_footer" size="small" label="Invoice Footer" defaultValue={data?.platform_settings?.invoice_footer || ''} fullWidth />
                  </Stack>
                  <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                    <TextField name="reason" size="small" label="Change Reason *" required fullWidth />
                    <Button type="submit" variant="contained">Save Platform Settings</Button>
                  </Stack>
                </Stack>
              </Box>
            </CardContent>
          </Card>
        )}
      </Stack>
    </DashboardContent>
  );
}
