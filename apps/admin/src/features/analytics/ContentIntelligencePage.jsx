'use client';

import { useCallback, useEffect, useState } from 'react';
import { useSearchParams } from 'next/navigation';
import {
  Alert,
  Avatar,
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
  ToggleButton,
  ToggleButtonGroup,
  Typography,
} from '@mui/material';
import { DashboardContent } from 'src/layouts/dashboard';
import { analyticsHubApi } from './analyticsHub.api';
import {
  AnalyticsDateFilterBar,
  AnalyticsKpiCard,
  AnalyticsSeriesChart,
  exportRowsToCsv,
  formatBdtMinor,
  PresetWindowSelect,
} from './components/AnalyticsWidgets';
import { ContentAutocompleteSelector } from './components/ContentAutocompleteSelector';

const TABS = ['overview', 'retention', 'series', 'profitability'];

export function ContentIntelligencePage() {
  const searchParams = useSearchParams();
  const initialTab = TABS.includes(searchParams.get('tab')) ? searchParams.get('tab') : 'overview';
  const [tab, setTab] = useState(initialTab);
  const handleTabChange = (_, next) => setTab(next);
  const [from, setFrom] = useState(() => new Date(Date.now() - 29 * 86400000).toISOString().slice(0, 10));
  const [to, setTo] = useState(() => new Date().toISOString().slice(0, 10));
  const [contentType, setContentType] = useState('');
  const [data, setData] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const [retSelected, setRetSelected] = useState(null);
  const [compareSelected, setCompareSelected] = useState(null);
  const [retVersion, setRetVersion] = useState('v1');
  const [retData, setRetData] = useState(null);
  const [compareRetData, setCompareRetData] = useState(null);
  const [retAsTable, setRetAsTable] = useState(false);
  const [previewInfo, setPreviewInfo] = useState(null);

  const [seriesSelected, setSeriesSelected] = useState(null);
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

  useEffect(() => {
    const qType = searchParams.get('content_type');
    const qId = searchParams.get('content_id');
    if (!qType || !qId) return;
    let cancelled = false;
    analyticsHubApi.contentSearch({ content_type: qType, limit: 25 }).then((items) => {
      if (cancelled) return;
      const match = (items || []).find((i) => String(i.content_id) === String(qId) && i.content_type === qType)
        || { content_type: qType, content_id: qId, title: `${qType} #${qId}` };
      if (qType === 'tvshow') {
        setSeriesSelected(match);
        analyticsHubApi.seriesProgression(String(qId), { from, to }).then((res) => { if (!cancelled) setSeriesData(res); }).catch(() => {});
      } else {
        setRetSelected(match);
        analyticsHubApi.retention({ content_type: qType, content_id: String(qId), media_version: 'v1', from, to })
          .then((res) => { if (!cancelled) setRetData(res); })
          .catch(() => {});
      }
    }).catch(() => {});
    return () => { cancelled = true; };
  }, [searchParams, from, to]);

  const loadRetention = async (selected = retSelected, version = retVersion, compare = compareSelected) => {
    if (!selected) {
      setError('Select a content title first.');
      return;
    }
    setError('');
    setPreviewInfo(null);
    try {
      const [primary, secondary] = await Promise.all([
        analyticsHubApi.retention({
          content_type: selected.content_type,
          content_id: String(selected.content_id),
          media_version: version || 'v1',
          from,
          to,
        }),
        compare
          ? analyticsHubApi.retention({
              content_type: compare.content_type,
              content_id: String(compare.content_id),
              media_version: 'v1',
              from,
              to,
            })
          : Promise.resolve(null),
      ]);
      setRetData(primary);
      setCompareRetData(secondary);
    } catch (err) {
      setError(err?.response?.data?.message || err?.message || 'Unable to load video retention.');
    }
  };

  const loadSeries = async () => {
    if (!seriesSelected) {
      setError('Select a TV series first.');
      return;
    }
    setError('');
    try {
      setSeriesData(await analyticsHubApi.seriesProgression(String(seriesSelected.content_id), { from, to }));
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
                <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 1.5 }}>
                  <Stack direction="row" spacing={1.5} alignItems="center">
                    <Typography variant="h6">Content Performance Leaderboard</Typography>
                    <Chip size="small" label={`Unique Viewers: ${data?.window_unique_viewers ?? 0}`} variant="outlined" />
                  </Stack>
                  <Button
                    size="small"
                    variant="outlined"
                    disabled={!(data?.leaderboard || []).length}
                    onClick={() =>
                      exportRowsToCsv(
                        `content-leaderboard-${from}-to-${to}.csv`,
                        ['Type', 'ID', 'Title', 'Impressions', 'Starts', 'Qualified Views', 'Unique Viewers', 'Watch Hours', 'Completion %', 'Errors'],
                        (data?.leaderboard || []).map((r) => [
                          r.content_type,
                          r.content_id,
                          r.title,
                          r.impressions,
                          r.playback_starts,
                          r.qualified_views,
                          r.unique_viewers,
                          r.watch_hours,
                          r.completion_rate_pct ?? '',
                          r.playback_errors,
                        ]),
                      )
                    }
                  >
                    Export CSV
                  </Button>
                </Stack>
                <TableContainer>
                  <Table size="small">
                    <TableHead>
                      <TableRow>
                        <TableCell>Content</TableCell>
                        <TableCell>Impressions</TableCell>
                        <TableCell>Starts</TableCell>
                        <TableCell>Qualified Views</TableCell>
                        <TableCell>Unique Viewers</TableCell>
                        <TableCell>Watch Hours</TableCell>
                        <TableCell>Completion</TableCell>
                        <TableCell>Errors</TableCell>
                        <TableCell>Drill-Down</TableCell>
                      </TableRow>
                    </TableHead>
                    <TableBody>
                      {(data?.leaderboard || []).map((row) => (
                        <TableRow key={`${row.content_type}-${row.content_id}`}>
                          <TableCell>
                            <Stack direction="row" spacing={1.25} alignItems="center">
                              <Avatar variant="rounded" src={row.poster_url || undefined} sx={{ width: 28, height: 36 }}>
                                {String(row.title || '?').slice(0, 1)}
                              </Avatar>
                              <Box>
                                <Typography variant="subtitle2">{row.title || `${row.content_type} #${row.content_id}`}</Typography>
                                <Typography variant="caption" color="text.secondary">{row.content_type} · #{row.content_id}</Typography>
                              </Box>
                            </Stack>
                          </TableCell>
                          <TableCell>{row.impressions}</TableCell>
                          <TableCell>{row.playback_starts}</TableCell>
                          <TableCell>{row.qualified_views}</TableCell>
                          <TableCell>{row.unique_viewers ?? 0}</TableCell>
                          <TableCell>{row.watch_hours}</TableCell>
                          <TableCell>{row.completion_rate_pct !== null ? `${row.completion_rate_pct}%` : '—'}</TableCell>
                          <TableCell>{row.playback_errors}</TableCell>
                          <TableCell>
                            <Button
                              size="small"
                              onClick={() => {
                                const sel = { content_type: row.content_type, content_id: row.content_id, title: row.title, poster_url: row.poster_url };
                                setRetSelected(sel);
                                handleTabChange(null, 'retention');
                                void loadRetention(sel, 'v1', compareSelected);
                              }}
                            >
                              Retention
                            </Button>
                          </TableCell>
                        </TableRow>
                      ))}
                      {(data?.leaderboard || []).length === 0 && (
                        <TableRow><TableCell colSpan={9} align="center">No rolled-up content metrics in this window.</TableCell></TableRow>
                      )}
                    </TableBody>
                  </Table>
                </TableContainer>
              </CardContent>
            </Card>

            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 0.5 }}>Release-Cohort Comparison (First 7 Days)</Typography>
                <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mb: 1.5 }}>
                  Compares equivalent 7-day post-release windows; titles under 7 days are explicitly marked incomplete.
                </Typography>
                <TableContainer>
                  <Table size="small">
                    <TableHead>
                      <TableRow>
                        <TableCell>Title</TableCell>
                        <TableCell>Release Date</TableCell>
                        <TableCell>Exposure</TableCell>
                        <TableCell>7d Qualified Views</TableCell>
                        <TableCell>7d Watch Hours</TableCell>
                        <TableCell>7d Completion</TableCell>
                      </TableRow>
                    </TableHead>
                    <TableBody>
                      {(data?.release_cohorts || []).map((rc) => (
                        <TableRow key={`rc-${rc.content_type}-${rc.content_id}`}>
                          <TableCell>{rc.title}</TableCell>
                          <TableCell>{rc.release_date}</TableCell>
                          <TableCell>
                            <Chip
                              size="small"
                              label={`${rc.exposure_days}d · ${rc.cohort_status === 'complete_7d' ? 'Complete' : 'Incomplete'}`}
                              color={rc.cohort_status === 'complete_7d' ? 'success' : 'warning'}
                              variant="outlined"
                            />
                          </TableCell>
                          <TableCell>{rc.qualified_views}</TableCell>
                          <TableCell>{rc.watch_hours}</TableCell>
                          <TableCell>{rc.completion_rate_pct !== null ? `${rc.completion_rate_pct}%` : '—'}</TableCell>
                        </TableRow>
                      ))}
                      {(data?.release_cohorts || []).length === 0 && (
                        <TableRow><TableCell colSpan={6} align="center">No release-cohort data available yet.</TableCell></TableRow>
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
            <AnalyticsDateFilterBar
              from={from}
              to={to}
              onFromChange={setFrom}
              onToChange={setTo}
              onRefresh={() => loadRetention()}
              actions={
                <ToggleButtonGroup
                  size="small"
                  exclusive
                  value={retAsTable ? 'table' : 'chart'}
                  onChange={(_, next) => {
                    if (next) setRetAsTable(next === 'table');
                  }}
                  sx={{ height: 40 }}
                >
                  <ToggleButton value="chart" sx={{ px: 1.75 }}>
                    Chart
                  </ToggleButton>
                  <ToggleButton value="table" sx={{ px: 1.75 }}>
                    Table
                  </ToggleButton>
                </ToggleButtonGroup>
              }
            >
              <ContentAutocompleteSelector
                value={retSelected}
                onChange={(opt) => setRetSelected(opt)}
                label="Select Content Title *"
              />
              <ContentAutocompleteSelector
                value={compareSelected}
                onChange={(opt) => setCompareSelected(opt)}
                label="Compare With (Optional)"
              />
              <TextField
                select
                size="small"
                label="Media Version"
                value={retVersion}
                onChange={(e) => setRetVersion(e.target.value)}
                sx={{ width: { xs: '100%', sm: 135 } }}
              >
                {(retData?.available_versions || ['v1']).map((v) => (
                  <MenuItem key={v} value={v}>{v}</MenuItem>
                ))}
              </TextField>
            </AnalyticsDateFilterBar>

            {retData && (
              <Stack direction="row" gap={1} flexWrap="wrap" useFlexGap>
                <Chip size="small" label={`Title: ${retData.title}`} />
                <Chip size="small" label={`Sample Size: ${retData.sample_size ?? 0} distinct viewers`} color="primary" variant="outlined" />
                <Chip
                  size="small"
                  label={`Telemetry Coverage: ${retData.telemetry_coverage_pct !== null ? `${retData.telemetry_coverage_pct}%` : 'Unavailable'}`}
                  variant="outlined"
                />
              </Stack>
            )}

            {previewInfo && (
              <Alert severity={previewInfo.preview_available ? 'info' : 'warning'} onClose={() => setPreviewInfo(null)}>
                {previewInfo.preview_available
                  ? `Authorized preview ready for ${previewInfo.title} at ${previewInfo.position_seconds}s (Media Asset #${previewInfo.media_asset_id}).`
                  : `No linked media asset available for preview at ${previewInfo.position_seconds}s.`}
              </Alert>
            )}

            {retAsTable ? (
              <Card>
                <CardContent>
                  <TableContainer>
                    <Table size="small">
                      <TableHead>
                        <TableRow>
                          <TableCell>Segment</TableCell>
                          <TableCell>Distinct Viewers</TableCell>
                          <TableCell>Retention %</TableCell>
                          <TableCell>Watch Sec</TableCell>
                          <TableCell>Replays</TableCell>
                          <TableCell>Fwd / Back Seeks</TableCell>
                          <TableCell>Abandonments</TableCell>
                          <TableCell>Preview</TableCell>
                        </TableRow>
                      </TableHead>
                      <TableBody>
                        {(retData?.buckets || []).map((b) => (
                          <TableRow key={b.bucket_index}>
                            <TableCell>{b.bucket_start_sec}s – {b.bucket_end_sec}s</TableCell>
                            <TableCell>{b.viewers_reached}</TableCell>
                            <TableCell>{b.retention_pct !== null ? `${b.retention_pct}%` : '—'}</TableCell>
                            <TableCell>{b.watch_seconds}</TableCell>
                            <TableCell>{b.replay_count}</TableCell>
                            <TableCell>{b.seek_forward_count} / {b.seek_backward_count}</TableCell>
                            <TableCell>{b.abandonment_count}</TableCell>
                            <TableCell>
                              <Button
                                size="small"
                                onClick={async () => {
                                  const res = await analyticsHubApi.previewPosition({
                                    content_type: retData.content_type,
                                    content_id: retData.content_id,
                                    position_seconds: b.bucket_start_sec,
                                  });
                                  setPreviewInfo(res);
                                }}
                              >
                                Preview
                              </Button>
                            </TableCell>
                          </TableRow>
                        ))}
                      </TableBody>
                    </Table>
                  </TableContainer>
                </CardContent>
              </Card>
            ) : (
              <AnalyticsSeriesChart
                title="Timestamp Audience Retention Curve"
                subheader="Distinct viewers reaching each 30-second segment (reconstructed from non-overlapping playback intervals)"
                type="line"
                categories={(retData?.buckets || []).map((b) => `${b.bucket_start_sec}s`)}
                series={[
                  { name: retData?.title || 'Primary Retention %', data: (retData?.buckets || []).map((b) => Number(b.retention_pct ?? 0)) },
                  ...(compareRetData
                    ? [{ name: compareRetData.title || 'Comparison Retention %', data: (retData?.buckets || []).map((b) => {
                        const match = (compareRetData.buckets || []).find((cb) => cb.bucket_index === b.bucket_index);
                        return Number(match?.retention_pct ?? 0);
                      }) }]
                    : []),
                ]}
                emptyText="Select a content title and click Apply Window to inspect retention."
              />
            )}
          </Stack>
        )}

        {tab === 'series' && (
          <Stack spacing={2.5}>
            <Stack direction="row" spacing={1.5} alignItems="center">
              <ContentAutocompleteSelector
                contentType="tvshow"
                value={seriesSelected}
                onChange={(opt) => setSeriesSelected(opt)}
                label="Select TV Series *"
              />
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
                          <TableCell>
                            <Stack direction="row" spacing={1} alignItems="center">
                              <Avatar variant="rounded" src={item.poster_url || undefined} sx={{ width: 24, height: 32 }}>
                                {String(item.title || '?').slice(0, 1)}
                              </Avatar>
                              <Box>
                                <Typography variant="body2">{item.title || `${item.content_type} #${item.content_id}`}</Typography>
                                <Typography variant="caption" color="text.secondary">{item.content_type} · #{item.content_id}</Typography>
                              </Box>
                            </Stack>
                          </TableCell>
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

            <Card>
              <CardContent>
                <Typography variant="h6" sx={{ mb: 0.5 }}>Release-Cohort Comparison (First 7 Days)</Typography>
                <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mb: 1.5 }}>
                  Compares equivalent 7-day post-release windows; titles under 7 days are explicitly marked incomplete.
                </Typography>
                <TableContainer>
                  <Table size="small">
                    <TableHead>
                      <TableRow>
                        <TableCell>Title</TableCell>
                        <TableCell>Release Date</TableCell>
                        <TableCell>Exposure</TableCell>
                        <TableCell>7d Qualified Views</TableCell>
                        <TableCell>7d Watch Hours</TableCell>
                        <TableCell>7d Completion</TableCell>
                      </TableRow>
                    </TableHead>
                    <TableBody>
                      {(data?.release_cohorts || []).map((rc) => (
                        <TableRow key={`rc-${rc.content_type}-${rc.content_id}`}>
                          <TableCell>{rc.title}</TableCell>
                          <TableCell>{rc.release_date}</TableCell>
                          <TableCell>
                            <Chip
                              size="small"
                              label={`${rc.exposure_days}d · ${rc.cohort_status === 'complete_7d' ? 'Complete' : 'Incomplete'}`}
                              color={rc.cohort_status === 'complete_7d' ? 'success' : 'warning'}
                              variant="outlined"
                            />
                          </TableCell>
                          <TableCell>{rc.qualified_views}</TableCell>
                          <TableCell>{rc.watch_hours}</TableCell>
                          <TableCell>{rc.completion_rate_pct !== null ? `${rc.completion_rate_pct}%` : '—'}</TableCell>
                        </TableRow>
                      ))}
                      {(data?.release_cohorts || []).length === 0 && (
                        <TableRow><TableCell colSpan={6} align="center">No release-cohort data available yet.</TableCell></TableRow>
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
