'use client';

import { useCallback, useEffect, useState } from 'react';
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
import { useUrlTabs } from 'src/hooks/use-url-tabs';
import { analyticsHubApi } from './analyticsHub.api';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  formatBdtMinor,
  PresetWindowSelect,
} from './components/AnalyticsWidgets';

const TABS = ['overview', 'retention', 'series', 'profitability'];

export function ContentIntelligencePage() {
  const [tab, handleTabChange] = useUrlTabs(TABS, 'overview');
  const [from, setFrom] = useState(() => new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10));
  const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10));
  const [contentType, setContentType] = useState('');
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const [retType, setRetType] = useState('movie');
  const [retId, setRetId] = useState('1');
  const [retData, setRetData] = useState(null);

  const [seriesId, setSeriesId] = useState('1');
  const [seriesData, setSeriesData] = useState(null);

  const [period, setPeriod] = useState(() => new Date().toISOString().slice(0, 7));
  const [profData, setProfData] = useState(null);

  const loadContent = useCallback(async () => {
    setLoading(true);
    setError('');
    try {
      const res = await analyticsHubApi.content({ from, to, content_type: contentType || undefined });
      setData(res);
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load content intelligence.');
    } finally {
      setLoading(false);
    }
  }, [from, to, contentType]);

  useEffect(() => {
    const id = setTimeout(() => { loadContent(); }, 0);
    return () => clearTimeout(id);
  }, [loadContent]);

  const loadRetention = async () => {
    setError('');
    try {
      setRetData(await analyticsHubApi.retention({ content_type: retType, content_id: Number(retId) || 1 }));
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load video retention.');
    }
  };

  const loadSeries = async () => {
    setError('');
    try {
      setSeriesData(await analyticsHubApi.seriesProgression(Number(seriesId) || 1));
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load series progression.');
    }
  };

  const loadProfitability = async () => {
    setError('');
    try {
      setProfData(await analyticsHubApi.profitability({ period }));
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load content profitability.');
    }
  };

  const trend = data?.daily_trend || [];

  return (
    <DashboardContent maxWidth="xl">
      <Stack spacing={3}>
        <Box>
          <Typography variant="h4">Content, Retention & Profitability Intelligence</Typography>
          <Typography variant="body2" color="text.secondary">
            Per-title engagement, timestamp retention curves, episode cohort progression, and contribution profitability (Asia/Dhaka).
          </Typography>
        </Box>

        {error && <Alert severity="error">{error}</Alert>}

        <Tabs value={tab} onChange={handleTabChange}>
          <Tab value="overview" label="Titles & Leaderboards" />
          <Tab value="retention" label="Video Audience Retention" />
          <Tab value="series" label="Series & Episode Progression" />
          <Tab value="profitability" label="Content Profitability" />
        </Tabs>

        {tab === 'overview' && (
          <Stack spacing={2.5}>
            <AnalyticsDateFilterBar from={from} to={to} onFromChange={setFrom} onToChange={setTo} onRefresh={loadContent}>
              <PresetWindowSelect onSelect={(f, t) => { setFrom(f); setTo(t); }} />
              <TextField select size="small" label="Content Type" value={contentType} onChange={(e) => setContentType(e.target.value)} sx={{ minWidth: 140 }}>
                <MenuItem value="">All</MenuItem>
                <MenuItem value="movie">Movies</MenuItem>
                <MenuItem value="tvshow">TV Series</MenuItem>
                <MenuItem value="episode">Episodes</MenuItem>
                <MenuItem value="video">Videos</MenuItem>
                <MenuItem value="livetv">Live TV</MenuItem>
              </TextField>
            </AnalyticsDateFilterBar>

            <Stack direction={{ xs: 'column', sm: 'row' }} spacing={2}>
              <AnalyticsKpiCard title="Published Movies" value={data?.catalog_counts?.published_movies ?? 0} loading={loading} />
              <AnalyticsKpiCard title="Published Series" value={data?.catalog_counts?.published_series ?? 0} loading={loading} />
              <AnalyticsKpiCard title="Published Episodes" value={data?.catalog_counts?.published_episodes ?? 0} loading={loading} />
              <AnalyticsKpiCard title="Active Live TV" value={data?.catalog_counts?.active_livetv_channels ?? 0} loading={loading} />
            </Stack>

            <AnalyticsSeriesChart
              title="Daily Content Engagement Trend"
              subheader="Qualified views vs playback starts"
              type="area"
              loading={loading}
              categories={trend.map((r) => r.metric_date)}
              series={[
                { name: 'Qualified Views', data: trend.map((r) => Number(r.qualified_views || 0)) },
                { name: 'Playback Starts', data: trend.map((r) => Number(r.playback_starts || 0)) },
              ]}
            />

            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 1.5 }}>Content Performance Leaderboard</Typography>
                <TableContainer>
                  <Table size="small">
                    <TableHead>
                      <TableRow>
                        <TableCell>Content</TableCell>
                        <TableCell>Impressions</TableCell>
                        <TableCell>Starts</TableCell>
                        <TableCell>Qualified Views</TableCell>
                        <TableCell>Watch Hours</TableCell>
                        <TableCell>Completion</TableCell>
                        <TableCell>Errors</TableCell>
                      </TableRow>
                    </TableHead>
                    <TableBody>
                      {(data?.leaderboard || []).map((row) => (
                        <TableRow key={`${row.content_type}-${row.content_id}`}>
                          <TableCell>{row.content_type} #{row.content_id}</TableCell>
                          <TableCell>{row.impressions}</TableCell>
                          <TableCell>{row.playback_starts}</TableCell>
                          <TableCell>{row.qualified_views}</TableCell>
                          <TableCell>{row.watch_hours}</TableCell>
                          <TableCell>{row.completion_rate_pct !== null ? `${row.completion_rate_pct}%` : '—'}</TableCell>
                          <TableCell>{row.playback_errors}</TableCell>
                        </TableRow>
                      ))}
                      {(data?.leaderboard || []).length === 0 && (
                        <TableRow><TableCell colSpan={7} align="center">No rolled-up content metrics in this window.</TableCell></TableRow>
                      )}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>
          </Stack>
        )}

        {tab === 'retention' && (
          <Stack spacing={2.5}>
            <Stack direction="row" spacing={1.5} alignItems="center">
              <TextField select size="small" label="Type" value={retType} onChange={(e) => setRetType(e.target.value)} sx={{ minWidth: 130 }}>
                <MenuItem value="movie">Movie</MenuItem>
                <MenuItem value="episode">Episode</MenuItem>
                <MenuItem value="video">Video</MenuItem>
              </TextField>
              <TextField size="small" label="Content ID" type="number" value={retId} onChange={(e) => setRetId(e.target.value)} />
              <Button variant="contained" onClick={loadRetention}>Load Retention Curve</Button>
            </Stack>
            <AnalyticsSeriesChart
              title="Timestamp Audience Retention Curve"
              subheader="Percentage of starting viewers per 10-second segment"
              type="line"
              categories={(retData?.buckets || []).map((b) => `${b.bucket_start_sec}s`)}
              series={[{ name: 'Retention %', data: (retData?.buckets || []).map((b) => Number(b.retention_pct ?? 0)) }]}
              emptyText="Select a content title with recorded playback heartbeats to inspect retention."
            />
          </Stack>
        )}

        {tab === 'series' && (
          <Stack spacing={2.5}>
            <Stack direction="row" spacing={1.5} alignItems="center">
              <TextField size="small" label="Series (Entertainment) ID" type="number" value={seriesId} onChange={(e) => setSeriesId(e.target.value)} />
              <Button variant="contained" onClick={loadSeries}>Load Episode Cohort Progression</Button>
            </Stack>
            <AnalyticsSeriesChart
              title="Episode-to-Episode Cohort Retention"
              subheader={seriesData ? `Baseline Episode #${seriesData.cohort_baseline_episode_id} (Cohort: ${seriesData.cohort_size} viewers)` : ''}
              type="bar"
              categories={(seriesData?.episodes || []).map((e) => e.name || `Ep #${e.episode_id}`)}
              series={[{ name: 'Cohort Retention %', data: (seriesData?.episodes || []).map((e) => Number(e.cohort_retention_pct ?? 0)) }]}
              emptyText="Load a series to inspect consistent episode cohort retention."
            />
          </Stack>
        )}

        {tab === 'profitability' && (
          <Stack spacing={2.5}>
            <Stack direction="row" spacing={1.5} alignItems="center">
              <TextField size="small" label="Period (YYYY-MM)" value={period} onChange={(e) => setPeriod(e.target.value)} />
              <Button variant="contained" onClick={loadProfitability}>Load Profitability</Button>
            </Stack>
            <Card>
              <CardContent>
                <TableContainer>
                  <Table size="small">
                    <TableHead>
                      <TableRow>
                        <TableCell>Content</TableCell>
                        <TableCell>Revenue</TableCell>
                        <TableCell>Royalties</TableCell>
                        <TableCell>Allocated Costs</TableCell>
                        <TableCell>Contribution Profit</TableCell>
                        <TableCell>ROI</TableCell>
                        <TableCell>Completeness</TableCell>
                      </TableRow>
                    </TableHead>
                    <TableBody>
                      {(profData?.items || []).map((item, idx) => (
                        <TableRow key={`${item.content_type}-${item.content_id}-${idx}`}>
                          <TableCell>{item.content_type} #{item.content_id}</TableCell>
                          <TableCell>{formatBdtMinor(item.revenue_minor)}</TableCell>
                          <TableCell>{formatBdtMinor(item.royalty_cost_minor)}</TableCell>
                          <TableCell>{formatBdtMinor(item.allocated_cost_minor)}</TableCell>
                          <TableCell>{formatBdtMinor(item.contribution_profit_minor)}</TableCell>
                          <TableCell>{item.roi_pct !== null ? `${item.roi_pct}%` : '—'}</TableCell>
                          <TableCell><Chip size="small" label={item.cost_completeness} /></TableCell>
                        </TableRow>
                      ))}
                      {(profData?.items || []).length === 0 && (
                        <TableRow><TableCell colSpan={7} align="center">No profitability records for {period}.</TableCell></TableRow>
                      )}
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
