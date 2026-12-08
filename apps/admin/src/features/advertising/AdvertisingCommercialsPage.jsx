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
import { advertisingOpsApi } from './advertisingOps.api';

const ADVERTISING_TABS = ['agencies', 'campaigns', 'experiments'];

export function AdvertisingCommercialsPage() {
  const { value: tab, onChange: handleTabChange } = useUrlTabs(ADVERTISING_TABS, 'agencies');
  const [data, setData] = useState(null);
  const [error, setError] = useState('');
  const [agencyName, setAgencyName] = useState('');
  const [advertiserName, setAdvertiserName] = useState('');

  const load = useCallback(async () => {
    setError('');
    try {
      setData(await advertisingOpsApi.overview());
    } catch (e) {
      setError(e?.response?.data?.message || e?.message || 'Unable to load advertising operations.');
    }
  }, []);

  useEffect(() => { load(); }, [load]);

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
                  <TextField size="small" label="New Agency Name" value={agencyName} onChange={(e) => setAgencyName(e.target.value)} />
                  <Button variant="contained" disabled={!agencyName.trim()} onClick={async () => { await advertisingOpsApi.storeAgency({ name: agencyName }); setAgencyName(''); await load(); }}>Add Agency</Button>
                  <TextField size="small" label="New Advertiser Name" value={advertiserName} onChange={(e) => setAdvertiserName(e.target.value)} />
                  <Button variant="contained" disabled={!advertiserName.trim()} onClick={async () => { await advertisingOpsApi.storeAdvertiser({ name: advertiserName, currency: 'BDT' }); setAdvertiserName(''); await load(); }}>Add Advertiser</Button>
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
