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
import { advertisingOpsApi } from './advertisingOps.api';

const ADVERTISING_TABS = ['agencies', 'campaigns', 'experiments'];
const NameSchema = zod.object({
  name: zod.string().trim().min(1, 'Name is required.'),
});

export function AdvertisingCommercialsPage() {
  const { value: tab, onChange: handleTabChange } = useUrlTabs('/dashboard/advertising/commercials', ADVERTISING_TABS, 'agencies');
  const [data, setData] = useState(null);
  const [error, setError] = useState('');

  const agencyMethods = useForm({ resolver: zodResolver(NameSchema), defaultValues: { name: '' } });
  const advertiserMethods = useForm({ resolver: zodResolver(NameSchema), defaultValues: { name: '' } });
  const agencyName = agencyMethods.watch('name');
  const advertiserName = advertiserMethods.watch('name');

  const load = useCallback(async () => {
    setError('');
    try {
      setData(await advertisingOpsApi.overview());
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to load advertising operations.');
    }
  }, []);

  useEffect(() => { load(); }, [load]);

  const handleAddAgency = agencyMethods.handleSubmit(async (values) => {
    setError('');
    try {
      await advertisingOpsApi.storeAgency({ name: values.name.trim() });
      agencyMethods.reset({ name: '' });
      await load();
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to add agency.');
    }
  });

  const handleAddAdvertiser = advertiserMethods.handleSubmit(async (values) => {
    setError('');
    try {
      await advertisingOpsApi.storeAdvertiser({ name: values.name.trim(), currency: 'BDT' });
      advertiserMethods.reset({ name: '' });
      await load();
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to add advertiser.');
    }
  });

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Advertising Agencies, Display Campaigns & Experiments</Typography>
          <Typography variant="body2" color="text.secondary">
            Manage ad agencies, advertisers, consent-enforced display campaigns, BDT ad invoices, and homepage A/B experiments.
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}

        <Tabs value={tab} onChange={handleTabChange}>
          <Tab value="agencies" label="Agencies & Advertisers" />
          <Tab value="campaigns" label="Display Campaigns & Invoices" />
          <Tab value="experiments" label="Homepage Experiments" />
        </Tabs>

        {tab === 'agencies' && (
          <Stack spacing={2}>
            <Card>
              <CardContent>
                <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
                  <Form methods={agencyMethods} onSubmit={handleAddAgency}>
                    <Stack direction="row" spacing={1.5}>
                      <Field.Text name="name" size="small" label="New Agency Name" fullWidth={false} />
                      <Button type="submit" variant="contained" disabled={!agencyName?.trim()}>Add Agency</Button>
                    </Stack>
                  </Form>
                  <Form methods={advertiserMethods} onSubmit={handleAddAdvertiser}>
                    <Stack direction="row" spacing={1.5}>
                      <Field.Text name="name" size="small" label="New Advertiser Name" fullWidth={false} />
                      <Button type="submit" variant="contained" disabled={!advertiserName?.trim()}>Add Advertiser</Button>
                    </Stack>
                  </Form>
                </Stack>
              </CardContent>
            </Card>
            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1 }}>Advertisers</Typography>
                <TableContainer>
                  <Table size="small">
                    <TableHead><TableRow><TableCell>ID</TableCell><TableCell>Name</TableCell><TableCell>Currency</TableCell><TableCell>Status</TableCell></TableRow></TableHead>
                    <TableBody>
                      {(data?.advertisers || []).map((a) => (
                        <TableRow key={a.id}><TableCell>{a.id}</TableCell><TableCell>{a.name}</TableCell><TableCell>{a.currency}</TableCell><TableCell><Chip size="small" label={a.status} /></TableCell></TableRow>
                      ))}
                      {(data?.advertisers || []).length === 0 && <TableRow><TableCell colSpan={4} align="center">No advertisers.</TableCell></TableRow>}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'campaigns' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Campaign</TableCell><TableCell>Format</TableCell><TableCell>Budget (minor)</TableCell><TableCell>Status</TableCell><TableCell>Action</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.display_campaigns || []).map((c) => (
                      <TableRow key={c.id}>
                        <TableCell>{c.name}</TableCell>
                        <TableCell>{c.format}</TableCell>
                        <TableCell>{c.budget_minor} {c.currency}</TableCell>
                        <TableCell><Chip size="small" label={c.status} /></TableCell>
                        <TableCell>{c.status === 'draft' && <Button size="small" onClick={async () => { await advertisingOpsApi.approveDisplayCampaign(c.id); await load(); }}>Approve</Button>}</TableCell>
                      </TableRow>
                    ))}
                    {(data?.display_campaigns || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No display campaigns.</TableCell></TableRow>}
                  </TableBody>
                </Table>
              </TableContainer>
            </CardContent>
          </Card>
        )}

        {tab === 'experiments' && (
          <Card>
            <CardContent>
              <TableContainer>
                <Table size="small">
                  <TableHead><TableRow><TableCell>Experiment</TableCell><TableCell>Region</TableCell><TableCell>Device</TableCell><TableCell>Split</TableCell><TableCell>Status</TableCell></TableRow></TableHead>
                  <TableBody>
                    {(data?.homepage_experiments || []).map((e) => (
                      <TableRow key={e.id}><TableCell>{e.name}</TableCell><TableCell>{e.target_region}</TableCell><TableCell>{e.target_device}</TableCell><TableCell>{e.traffic_split_pct}%</TableCell><TableCell><Chip size="small" label={e.status} /></TableCell></TableRow>
                    ))}
                    {(data?.homepage_experiments || []).length === 0 && <TableRow><TableCell colSpan={5} align="center">No homepage experiments.</TableCell></TableRow>}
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
