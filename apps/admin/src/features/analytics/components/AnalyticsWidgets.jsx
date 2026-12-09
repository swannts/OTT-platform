'use client';

import {
  Alert,
  Box,
  Button,
  Card,
  CardContent,
  Chip,
  MenuItem,
  Skeleton,
  Stack,
  TextField,
  Typography,
} from '@mui/material';
import { Chart, useChart } from 'src/components/chart';

export function formatBdtMinor(minor) {
  if (minor === null || minor === undefined) return 'Unavailable';
  return `BDT ${(Number(minor) / 100).toLocaleString('en-BD', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  })}`;
}

export function AnalyticsKpiCard({ title, value, subtitle, badge, loading }) {
  return (
    <Card sx={{ flex: 1, minWidth: 180 }}>
      <CardContent>
        <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={1}>
          <Typography variant="caption" color="text.secondary">
            {title}
          </Typography>
          {badge && <Chip size="small" label={badge} variant="outlined" />}
        </Stack>
        {loading ? (
          <Skeleton variant="text" width="60%" height={36} />
        ) : (
          <Typography variant="h5" sx={{ mt: 0.5 }}>
            {value ?? 'Unavailable'}
          </Typography>
        )}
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
  emptyText = 'No recorded data for the selected window.',
}) {
  const chartOptions = useChart({
    chart: { stacked },
    plotOptions: { bar: { horizontal } },
    xaxis: { categories },
    tooltip: { shared: type !== 'donut' && type !== 'pie' },
    labels: type === 'donut' || type === 'pie' ? categories : undefined,
  });

  const hasData =
    Array.isArray(series) &&
    series.length > 0 &&
    (type === 'donut' || type === 'pie' ? series.some((v) => Number(v) > 0) : categories.length > 0);

  return (
    <Card>
      <CardContent>
        <Typography variant="h6">{title}</Typography>
        {subheader && (
          <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mb: 1.5 }}>
            {subheader}
          </Typography>
        )}
        {loading ? (
          <Skeleton variant="rounded" height={height} />
        ) : hasData ? (
          <Chart type={type} series={series} options={chartOptions} height={height} />
        ) : (
          <Alert severity="info" sx={{ mt: 1 }}>
            {emptyText}
          </Alert>
        )}
      </CardContent>
    </Card>
  );
}

export function AnalyticsDateFilterBar({ from, to, onFromChange, onToChange, onRefresh, children }) {
  return (
    <Stack direction={{ xs: 'column', sm: 'row' }} spacing={1.5} alignItems={{ sm: 'center' }} flexWrap="wrap">
      <TextField
        size="small"
        type="date"
        label="From (Asia/Dhaka)"
        value={from}
        onChange={(e) => onFromChange(e.target.value)}
        InputLabelProps={{ shrink: true }}
      />
      <TextField
        size="small"
        type="date"
        label="To (Asia/Dhaka)"
        value={to}
        onChange={(e) => onToChange(e.target.value)}
        InputLabelProps={{ shrink: true }}
      />
      {children}
      <Button variant="contained" size="small" onClick={onRefresh}>
        Apply Window
      </Button>
    </Stack>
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
        const days = val === '7d' ? 6 : val === '90d' ? 89 : 29;
        const fromDate = new Date(dhakaNow.getTime() - days * 86400000);
        onSelect(fmt(fromDate), to);
      }}
      sx={{ minWidth: 160 }}
    >
      <MenuItem value="today">Today</MenuItem>
      <MenuItem value="yesterday">Yesterday</MenuItem>
      <MenuItem value="7d">Last 7 days</MenuItem>
      <MenuItem value="30d">Last 30 days</MenuItem>
      <MenuItem value="90d">Last 90 days</MenuItem>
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
