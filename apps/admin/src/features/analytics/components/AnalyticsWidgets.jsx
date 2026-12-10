'use client';

import dayjs from 'dayjs';
import { useState } from 'react';
import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  Dialog,
  DialogContent,
  DialogTitle,
  IconButton,
  MenuItem,
  Skeleton,
  Stack,
  Table,
  TableBody,
  TableCell,
  TableContainer,
  TableHead,
  TableRow,
  TextField,
  ToggleButton,
  ToggleButtonGroup,
  Tooltip,
  Typography,
} from '@mui/material';
import { DatePicker } from '@mui/x-date-pickers/DatePicker';

import { formatStr } from 'src/utils/format-time';
import { Iconify } from 'src/components/iconify';
import { Chart, useChart } from 'src/components/chart';

export function formatBdtMinor(minor) {
  if (minor === null || minor === undefined) return 'Unavailable';
  return `BDT ${(Number(minor) / 100).toLocaleString('en-BD', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })}`;
}

export function AnalyticsKpiCard({
  title,
  value,
  subtitle,
  badge,
  loading,
  deltaPct,
  sparkline,
  color = 'primary',
  onClick,
}) {
  const sparkOptions = useChart({
    chart: { sparkline: { enabled: true } },
    stroke: { width: 2, curve: 'smooth' },
    fill: { opacity: 0.2 },
    tooltip: {
      fixed: { enabled: false },
      x: { show: false },
      y: {
        formatter: (v) => (typeof v === 'number' ? v.toLocaleString() : v),
        title: { formatter: () => '' },
      },
      marker: { show: false },
    },
  });

  const hasSpark = Array.isArray(sparkline) && sparkline.length > 1;
  const deltaNum = deltaPct !== null && deltaPct !== undefined ? Number(deltaPct) : null;

  return (
    <Card
      onClick={onClick}
      sx={{
        flex: 1,
        width: '100%',
        height: '100%',
        minHeight: 168,
        minWidth: 185,
        display: 'flex',
        flexDirection: 'column',
        cursor: onClick ? 'pointer' : 'default',
        transition: 'box-shadow 0.2s ease',
        '&:hover': onClick ? { boxShadow: (theme) => theme.customShadows?.z8 || 4 } : undefined,
      }}
    >
      <CardContent
        sx={{
          flex: 1,
          display: 'flex',
          flexDirection: 'column',
          justifyContent: 'space-between',
          pb: 2,
        }}
      >
        <Box>
          <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={1}>
            <Typography variant="caption" color="text.secondary" noWrap>
              {title}
            </Typography>
            <Stack direction="row" spacing={0.5} alignItems="center">
              {deltaNum !== null && !Number.isNaN(deltaNum) && (
                <Chip
                  size="small"
                  color={deltaNum > 0 ? 'success' : deltaNum < 0 ? 'error' : 'default'}
                  variant="soft"
                  label={`${deltaNum > 0 ? '+' : ''}${deltaNum}%`}
                  sx={{ height: 20, fontSize: '0.6875rem' }}
                />
              )}
              {badge && <Chip size="small" label={badge} variant="outlined" sx={{ height: 20 }} />}
            </Stack>
          </Stack>

          {loading ? (
            <Skeleton variant="text" width="60%" height={36} />
          ) : (
            <Typography variant="h5" sx={{ mt: 0.5, color: value === 'Unavailable' ? 'text.secondary' : `${color}.main` }}>
              {value ?? 'Unavailable'}
            </Typography>
          )}
        </Box>

        <Box sx={{ mt: 1, minHeight: 38 }}>
          {hasSpark && !loading && (
            <Chart
              type="area"
              series={[{ name: title, data: sparkline.map((v) => Number(v || 0)) }]}
              options={sparkOptions}
              height={38}
            />
          )}
        </Box>

        {subtitle && (
          <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mt: 0.5 }}>
            {subtitle}
          </Typography>
        )}
      </CardContent>
    </Card>
  );
}

export function AnalyticsSeriesChart({
  title,
  subheader,
  type = 'area',
  categories = [],
  series = [],
  height = 300,
  stacked = false,
  horizontal = false,
  loading = false,
  error = '',
  onRetry,
  emptyText = 'No recorded data for the selected window.',
  allowTypeSwitch = false,
  allowTableToggle = true,
  allowCsvExport = true,
  allowFullscreen = true,
  unit = '',
  valueFormatter,
  actionSlot,
}) {
  const [viewMode, setViewMode] = useState('chart');
  const [activeType, setActiveType] = useState(type);
  const [fullscreen, setFullscreen] = useState(false);

  const effectiveType = allowTypeSwitch ? activeType : type;
  const isCircular = effectiveType === 'donut' || effectiveType === 'pie' || effectiveType === 'radialBar';
  const isHeatmap = effectiveType === 'heatmap';

  const chartOptions = useChart({
    chart: {
      stacked,
      toolbar: { show: true, tools: { download: true, zoom: true, zoomin: true, zoomout: true, reset: true } },
    },
    plotOptions: {
      bar: { horizontal, borderRadius: 4, columnWidth: '58%' },
    },
    ...(isCircular ? { labels: Array.isArray(categories) ? categories : [] } : { xaxis: { categories: Array.isArray(categories) ? categories : [] } }),
    ...(valueFormatter ? { yaxis: { labels: { formatter: (val) => valueFormatter(val) } } } : {}),
    tooltip: {
      shared: !isCircular && !isHeatmap && Array.isArray(series) && series.length > 1,
      intersect: false,
      ...(valueFormatter
        ? {
            y: {
              formatter: (val) => valueFormatter(val),
              title: { formatter: (seriesName) => `${seriesName}: ` },
            },
          }
        : {}),
    },
    dataLabels: { enabled: isCircular },
  });

  const hasData =
    Array.isArray(series) &&
    series.length > 0 &&
    (isCircular
      ? series.some((v) => Number(v) > 0)
      : isHeatmap
        ? series.some((s) => Array.isArray(s?.data) && s.data.length > 0)
        : Array.isArray(categories) && categories.length > 0 && series.every((s) => Array.isArray(s?.data)));

  const handleCsvExport = () => {
    if (!hasData) return;
    if (isCircular) {
      exportRowsToCsv(
        `${title.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.csv`,
        ['Label', unit ? `Value (${unit})` : 'Value'],
        categories.map((cat, idx) => [cat, series[idx] ?? 0]),
      );
      return;
    }
    const headers = ['Category', ...series.map((s) => s.name || 'Series')];
    const rows = categories.map((cat, idx) => [
      cat,
      ...series.map((s) => (Array.isArray(s.data) ? s.data[idx] ?? 0 : 0)),
    ]);
    exportRowsToCsv(`${title.toLowerCase().replace(/[^a-z0-9]+/g, '-')}.csv`, headers, rows);
  };

  const renderTable = () => {
    if (!hasData) return null;
    if (isCircular) {
      return (
        <TableContainer sx={{ maxHeight: 320 }}>
          <Table size="small" stickyHeader>
            <TableHead>
              <TableRow>
                <TableCell>Category</TableCell>
                <TableCell align="right">{unit || 'Value'}</TableCell>
              </TableRow>
            </TableHead>
            <TableBody>
              {categories.map((cat, idx) => (
                <TableRow key={`${cat}-${idx}`}>
                  <TableCell>{cat}</TableCell>
                  <TableCell align="right">
                    {valueFormatter ? valueFormatter(series[idx] ?? 0) : Number(series[idx] ?? 0).toLocaleString()}
                  </TableCell>
                </TableRow>
              ))}
            </TableBody>
          </Table>
        </TableContainer>
      );
    }
    return (
      <TableContainer sx={{ maxHeight: 320 }}>
        <Table size="small" stickyHeader>
          <TableHead>
            <TableRow>
              <TableCell>Period / Category</TableCell>
              {series.map((s) => (
                <TableCell key={s.name} align="right">
                  {s.name}
                </TableCell>
              ))}
            </TableRow>
          </TableHead>
          <TableBody>
            {categories.map((cat, idx) => (
              <TableRow key={`${cat}-${idx}`}>
                <TableCell>{cat}</TableCell>
                {series.map((s) => {
                  const val = Array.isArray(s.data) ? s.data[idx] ?? 0 : 0;
                  return (
                    <TableCell key={s.name} align="right">
                      {valueFormatter ? valueFormatter(val) : typeof val === 'number' ? val.toLocaleString() : String(val)}
                    </TableCell>
                  );
                })}
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </TableContainer>
    );
  };

  const renderChartBody = (chartHeight) => {
    if (error) {
      return (
        <Alert
          severity="error"
          sx={{ mt: 1 }}
          action={onRetry ? <Button color="inherit" size="small" onClick={onRetry}>Retry</Button> : undefined}
        >
          {error}
        </Alert>
      );
    }
    if (loading) {
      return <Skeleton variant="rounded" height={chartHeight} />;
    }
    if (!hasData) {
      return (
        <Alert severity="info" sx={{ mt: 1 }}>
          {emptyText}
        </Alert>
      );
    }
    return (
      <Stack spacing={2}>
        {(viewMode === 'chart' || viewMode === 'both') && (
          <Chart type={effectiveType} series={series} options={chartOptions} height={chartHeight} />
        )}
        {(viewMode === 'table' || viewMode === 'both') && renderTable()}
      </Stack>
    );
  };

  return (
    <>
      <Card sx={{ height: '100%' }}>
        <CardContent>
          <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'flex-start' }} spacing={1} sx={{ mb: 1.5 }}>
            <Box>
              <Typography variant="h6">{title}</Typography>
              {subheader && (
                <Typography variant="caption" color="text.secondary" sx={{ display: 'block' }}>
                  {subheader}
                </Typography>
              )}
            </Box>
            <Stack direction="row" spacing={0.75} alignItems="center" flexWrap="wrap">
              {actionSlot}
              {allowTypeSwitch && !isCircular && !isHeatmap && (
                <ToggleButtonGroup
                  size="small"
                  exclusive
                  value={activeType}
                  onChange={(_, next) => next && setActiveType(next)}
                >
                  <ToggleButton value="area">Area</ToggleButton>
                  <ToggleButton value="line">Line</ToggleButton>
                  <ToggleButton value="bar">Bar</ToggleButton>
                </ToggleButtonGroup>
              )}
              {allowTableToggle && hasData && !isHeatmap && (
                <ToggleButtonGroup
                  size="small"
                  exclusive
                  value={viewMode}
                  onChange={(_, next) => next && setViewMode(next)}
                >
                  <ToggleButton value="chart">Graph</ToggleButton>
                  <ToggleButton value="table">Table</ToggleButton>
                  <ToggleButton value="both">Both</ToggleButton>
                </ToggleButtonGroup>
              )}
              {allowCsvExport && hasData && !isHeatmap && (
                <Tooltip title="Export CSV">
                  <IconButton size="small" onClick={handleCsvExport}>
                    <Iconify icon="solar:download-minimalistic-bold" width={18} />
                  </IconButton>
                </Tooltip>
              )}
              {allowFullscreen && hasData && (
                <Tooltip title="Fullscreen">
                  <IconButton size="small" onClick={() => setFullscreen(true)}>
                    <Iconify icon="solar:maximize-square-bold" width={18} />
                  </IconButton>
                </Tooltip>
              )}
            </Stack>
          </Stack>
          {renderChartBody(height)}
        </CardContent>
      </Card>

      <Dialog open={fullscreen} onClose={() => setFullscreen(false)} maxWidth="xl" fullWidth>
        <DialogTitle>
          <Stack direction="row" justifyContent="space-between" alignItems="center">
            <Typography variant="h6">{title}</Typography>
            <Button size="small" onClick={() => setFullscreen(false)}>Close</Button>
          </Stack>
        </DialogTitle>
        <DialogContent dividers>{renderChartBody(520)}</DialogContent>
      </Dialog>
    </>
  );
}

export function AnalyticsDateFilterBar({ from, to, onFromChange, onToChange, onRefresh, actions, children }) {
  const fromValue = from && dayjs(from).isValid() ? dayjs(from) : null;
  const toValue = to && dayjs(to).isValid() ? dayjs(to) : null;

  return (
    <Card sx={{ p: 2 }}>
      <Stack
        direction={{ xs: 'column', md: 'row' }}
        spacing={1.5}
        alignItems={{ xs: 'stretch', md: 'center' }}
        justifyContent="space-between"
        flexWrap="wrap"
        useFlexGap
      >
        <Box sx={{ display: 'flex', flexWrap: 'wrap', gap: 1.5, alignItems: 'center', flex: '1 1 auto' }}>
          <DatePicker
            label="From (Asia/Dhaka)"
            value={fromValue}
            onChange={(newValue) =>
              onFromChange(newValue && dayjs(newValue).isValid() ? dayjs(newValue).format('YYYY-MM-DD') : '')
            }
            format={formatStr.split.date}
            slotProps={{
              actionBar: { actions: ['clear', 'today', 'accept'] },
              textField: { size: 'small', sx: { width: { xs: '100%', sm: 175 } } },
            }}
          />
          <DatePicker
            label="To (Asia/Dhaka)"
            value={toValue}
            onChange={(newValue) =>
              onToChange(newValue && dayjs(newValue).isValid() ? dayjs(newValue).format('YYYY-MM-DD') : '')
            }
            format={formatStr.split.date}
            slotProps={{
              actionBar: { actions: ['clear', 'today', 'accept'] },
              textField: { size: 'small', sx: { width: { xs: '100%', sm: 175 } } },
            }}
          />
          {children}
        </Box>
        <Stack
          direction="row"
          spacing={1}
          alignItems="center"
          justifyContent={{ xs: 'flex-end', md: 'flex-end' }}
          flexShrink={0}
        >
          {actions}
          <Button
            variant="contained"
            size="medium"
            onClick={onRefresh}
            sx={{ height: 40, px: 2.25, whiteSpace: 'nowrap' }}
          >
            Apply Window
          </Button>
        </Stack>
      </Stack>
    </Card>
  );
}

export function PresetWindowSelect({ onSelect }) {
  return (
    <TextField
      select
      size="small"
      label="Preset (Asia/Dhaka)"
      defaultValue="30d"
      onChange={(e) => {
        const now = new Date();
        const dhakaNow = new Date(now.toLocaleString('en-US', { timeZone: 'Asia/Dhaka' }));
        const fmt = (d) =>
          `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
        const val = e.target.value;
        if (val === 'today') {
          const d = fmt(dhakaNow);
          onSelect(d, d);
          return;
        }
        if (val === 'yesterday') {
          const y = new Date(dhakaNow.getTime() - 86400000);
          const d = fmt(y);
          onSelect(d, d);
          return;
        }
        const to = fmt(dhakaNow);
        const days = val === '7d' ? 6 : val === '90d' ? 89 : val === '12m' ? 364 : 29;
        const fromDate = new Date(dhakaNow.getTime() - days * 86400000);
        onSelect(fmt(fromDate), to);
      }}
      sx={{ minWidth: { xs: '100%', sm: 165 } }}
    >
      <MenuItem value="today">Today</MenuItem>
      <MenuItem value="yesterday">Yesterday</MenuItem>
      <MenuItem value="7d">Last 7 days</MenuItem>
      <MenuItem value="30d">Last 30 days</MenuItem>
      <MenuItem value="90d">Last 90 days</MenuItem>
      <MenuItem value="12m">Last 12 months</MenuItem>
    </TextField>
  );
}

export function exportRowsToCsv(filename, headers, rows) {
  const safeCell = (val) => {
    const str = String(val ?? '');
    const neutralized = /^[=+\-@\t\r]/.test(str) ? `'${str}` : str;
    return `"${neutralized.replace(/"/g, '""')}"`;
  };
  const csv = [headers.map(safeCell).join(','), ...rows.map((r) => r.map(safeCell).join(','))].join('\n');
  const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  a.click();
  URL.revokeObjectURL(url);
}
