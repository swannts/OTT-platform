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

export function getDhakaDate(offsetDays = 0) {
  const target = new Date(Date.now() + offsetDays * 86400000);
  return new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Dhaka',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).format(target);
}

export function formatBdtMinor(minor) {
  if (minor === null || minor === undefined) return 'Unavailable';
  const amount = Number(minor) / 100;
  const formatted = Math.abs(amount).toLocaleString('en-BD', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  });
  return amount < 0 ? `-৳${formatted}` : `৳${formatted}`;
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
  icon,
  onClick,
}) {
  const sparkOptions = useChart({
    chart: { sparkline: { enabled: true } },
    stroke: { width: 2, curve: 'smooth' },
    fill: { opacity: 0.16 },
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
  const isUnavailable = value === 'Unavailable' || value === null || value === undefined;
  const valueText = String(value ?? 'Unavailable');
  const valueLen = valueText.length;
  const adaptiveFontSize =
    valueLen > 16
      ? { xs: '0.85rem', sm: '0.95rem', lg: '1.0rem' }
      : valueLen > 12
        ? { xs: '0.9rem', sm: '1.02rem', lg: '1.1rem' }
        : valueLen > 8
          ? { xs: '0.95rem', sm: '1.1rem', lg: '1.22rem' }
          : { xs: '1.05rem', sm: '1.3rem', lg: '1.45rem' };

  return (
    <Card
      onClick={onClick}
      sx={{
        flex: 1,
        width: '100%',
        height: '100%',
        minHeight: hasSpark ? 156 : 104,
        minWidth: { xs: 0, sm: 180 },
        display: 'flex',
        flexDirection: 'column',
        position: 'relative',
        overflow: 'hidden',
        borderRadius: 2,
        bgcolor: 'background.paper',
        border: (theme) => `1px solid ${theme.vars.palette.divider}`,
        boxShadow: (theme) => `0 1px 3px 0 ${theme.vars.palette.action.hover}`,
        cursor: onClick ? 'pointer' : 'default',
        transition: 'border-color 0.2s ease, box-shadow 0.2s ease, transform 0.2s ease',
        '&::before': {
          content: '""',
          position: 'absolute',
          top: 0,
          left: 0,
          right: 0,
          height: 3,
          bgcolor: (theme) => theme.vars.palette[color]?.main || theme.vars.palette.primary.main,
          opacity: isUnavailable ? 0.25 : 0.85,
        },
        '&:hover': onClick
          ? {
              borderColor: (theme) => theme.vars.palette[color]?.main || theme.vars.palette.primary.main,
              boxShadow: (theme) => theme.customShadows?.z8 || 4,
              transform: 'translateY(-1px)',
            }
          : {
              borderColor: (theme) => theme.vars.palette.text.disabled,
            },
      }}
    >
      <CardContent
        sx={{
          flex: 1,
          display: 'flex',
          flexDirection: 'column',
          justifyContent: 'space-between',
          p: { xs: 1.25, sm: 2.25 },
          '&:last-child': { pb: { xs: 1.25, sm: 2.25 } },
        }}
      >
        <Box>
          <Stack direction="row" justifyContent="space-between" alignItems="center" spacing={1}>
            <Stack direction="row" spacing={0.75} alignItems="center" sx={{ minWidth: 0 }}>
              <Box
                component="span"
                sx={{
                  width: 8,
                  height: 8,
                  borderRadius: '50%',
                  flexShrink: 0,
                  bgcolor: (theme) => theme.vars.palette[color]?.main || theme.vars.palette.primary.main,
                  opacity: isUnavailable ? 0.35 : 1,
                }}
              />
              <Typography
                variant="subtitle2"
                color="text.secondary"
                noWrap
                sx={{ fontSize: '0.8125rem', fontWeight: 600 }}
              >
                {title}
              </Typography>
            </Stack>
            <Stack direction="row" spacing={0.5} alignItems="center" flexShrink={0}>
              {deltaNum !== null && !Number.isNaN(deltaNum) && (
                <Chip
                  size="small"
                  color={deltaNum > 0 ? 'success' : deltaNum < 0 ? 'error' : 'default'}
                  variant="soft"
                  label={`${deltaNum > 0 ? '+' : ''}${deltaNum}%`}
                  sx={{ height: 22, fontSize: '0.7rem', fontWeight: 700 }}
                />
              )}
              {badge && <Chip size="small" label={badge} variant="soft" sx={{ height: 22, fontWeight: 600 }} />}
              {icon}
            </Stack>
          </Stack>

          {loading ? (
            <Skeleton variant="text" width="55%" height={40} sx={{ mt: 1 }} />
          ) : (
            <Typography
              variant="h4"
              noWrap
              title={valueText}
              sx={{
                mt: { xs: 0.75, sm: 1.25 },
                fontSize: adaptiveFontSize,
                lineHeight: 1.25,
                whiteSpace: 'nowrap',
                overflow: 'hidden',
                textOverflow: 'ellipsis',
                fontWeight: 700,
                letterSpacing: '-0.02em',
                fontVariantNumeric: 'tabular-nums',
                color: isUnavailable ? 'text.disabled' : 'text.primary',
              }}
            >
              {valueText}
            </Typography>
          )}
        </Box>

        {hasSpark && !loading && (
          <Box sx={{ mt: 1.25, height: 38 }}>
            <Chart
              type="area"
              series={[{ name: title, data: sparkline.map((v) => Number(v || 0)) }]}
              options={sparkOptions}
              height={38}
            />
          </Box>
        )}

        {subtitle && (
          <Typography variant="caption" color="text.secondary" sx={{ display: 'block', mt: hasSpark ? 1 : 0.75 }}>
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
  allowedTypes = ['area', 'line', 'bar'],
  allowTableToggle = true,
  allowCsvExport = true,
  allowFullscreen = true,
  unit = '',
  annotations = null,
  valueFormatter,
  actionSlot,
}) {
  const [viewMode, setViewMode] = useState('chart');
  const [activeType, setActiveType] = useState(type);
  const [fullscreen, setFullscreen] = useState(false);

  const normalizedType = allowTypeSwitch && allowedTypes.includes(activeType) ? activeType : type;
  const effectiveType = normalizedType;
  const isCircular = effectiveType === 'donut' || effectiveType === 'pie' || effectiveType === 'radialBar';
  const isHeatmap = effectiveType === 'heatmap';

  const safeCategories = (Array.isArray(categories) ? categories : []).map((cat) =>
    cat === null || cat === undefined ? '' : String(cat),
  );
  const safeSeries = isCircular
    ? (Array.isArray(series) ? series : []).map((v) => (Number.isFinite(Number(v)) ? Number(v) : 0))
    : (Array.isArray(series) ? series : []).map((s) => ({
        name: s?.name ? String(s.name) : 'Series',
        data: Array.isArray(s?.data)
          ? s.data.map((v) => (v && typeof v === 'object' ? v : Number.isFinite(Number(v)) ? Number(v) : 0))
          : [],
      }));

  const chartOptions = useChart({
    chart: {
      stacked,
      toolbar: { show: true, tools: { download: true, zoom: true, zoomin: true, zoomout: true, reset: true } },
    },
    plotOptions: {
      bar: { horizontal, borderRadius: 4, columnWidth: '58%' },
    },
    ...(annotations ? { annotations } : {}),
    ...(isCircular ? { labels: safeCategories } : { xaxis: { categories: safeCategories } }),
    ...(valueFormatter ? { yaxis: { labels: { formatter: (val) => valueFormatter(val) } } } : {}),
    tooltip: {
      shared: !isCircular && !isHeatmap && safeSeries.length > 1,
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
    safeSeries.length > 0 &&
    (isCircular
      ? safeSeries.some((v) => Number(v) > 0)
      : isHeatmap
        ? safeSeries.some((s) => Array.isArray(s?.data) && s.data.length > 0)
        : safeCategories.length > 0 && safeSeries.every((s) => Array.isArray(s?.data) && s.data.length > 0));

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
          <Chart type={effectiveType} series={safeSeries} options={chartOptions} height={chartHeight} />
        )}
        {(viewMode === 'table' || viewMode === 'both') && renderTable()}
      </Stack>
    );
  };

  return (
    <>
      <Card sx={{ height: '100%', minWidth: 0 }}>
        <CardContent sx={{ p: { xs: 1.5, sm: 2.5 }, '&:last-child': { pb: { xs: 1.5, sm: 2.5 } } }}>
          <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'flex-start' }} spacing={1} sx={{ mb: 1.5, minWidth: 0 }}>
            <Box sx={{ minWidth: 0, flex: '1 1 0%' }}>
              <Typography variant="h6" sx={{ fontSize: { xs: '0.875rem', sm: '0.95rem', md: '1rem' }, lineHeight: 1.3 }}>
                {title}
              </Typography>
              {subheader && (
                <Typography variant="caption" color="text.secondary" sx={{ display: 'block' }}>
                  {subheader}
                </Typography>
              )}
            </Box>
            <Stack direction="row" useFlexGap spacing={0.5} alignItems="center" flexWrap="wrap" sx={{ minWidth: 0, maxWidth: '100%', flexShrink: 0, '& .MuiToggleButton-root': { px: 0.75, py: 0.35, fontSize: '0.72rem' } }}>
              {actionSlot}
              {allowTypeSwitch && !isCircular && !isHeatmap && (
                <ToggleButtonGroup
                  size="small"
                  exclusive
                  aria-label={`${title} chart type`}
                  value={effectiveType}
                  onChange={(_, next) => next && setActiveType(next)}
                >
                  {allowedTypes.includes('area') && <ToggleButton value="area">Area</ToggleButton>}
                  {allowedTypes.includes('line') && <ToggleButton value="line">Line</ToggleButton>}
                  {allowedTypes.includes('bar') && <ToggleButton value="bar">Bar</ToggleButton>}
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
  const fmtParts = (dStr) => {
    const [y, m, d] = dStr.split('-').map(Number);
    return { y, m, d };
  };

  return (
    <TextField
      select
      size="small"
      label="Preset (Asia/Dhaka)"
      defaultValue="30d"
      onChange={(e) => {
        const val = e.target.value;
        const todayStr = getDhakaDate(0);
        const { y, m } = fmtParts(todayStr);

        if (val === 'today') {
          onSelect(todayStr, todayStr);
          return;
        }
        if (val === 'yesterday') {
          const yest = getDhakaDate(-1);
          onSelect(yest, yest);
          return;
        }
        if (val === 'mtd') {
          onSelect(`${y}-${String(m).padStart(2, '0')}-01`, todayStr);
          return;
        }
        if (val === 'last_month') {
          const prevMonth = m === 1 ? 12 : m - 1;
          const prevYear = m === 1 ? y - 1 : y;
          const lastDay = new Date(Date.UTC(prevYear, prevMonth, 0)).getUTCDate();
          const pm = String(prevMonth).padStart(2, '0');
          onSelect(`${prevYear}-${pm}-01`, `${prevYear}-${pm}-${String(lastDay).padStart(2, '0')}`);
          return;
        }
        if (val === 'qtd') {
          const qStartMonth = Math.floor((m - 1) / 3) * 3 + 1;
          onSelect(`${y}-${String(qStartMonth).padStart(2, '0')}-01`, todayStr);
          return;
        }
        if (val === 'ytd') {
          onSelect(`${y}-01-01`, todayStr);
          return;
        }
        const offsetMap = { '7d': -6, '14d': -13, '30d': -29, '90d': -89, '12m': -364 };
        onSelect(getDhakaDate(offsetMap[val] ?? -29), todayStr);
      }}
      sx={{ minWidth: { xs: '100%', sm: 175 } }}
    >
      <MenuItem value="today">Today</MenuItem>
      <MenuItem value="yesterday">Yesterday</MenuItem>
      <MenuItem value="7d">Last 7 days</MenuItem>
      <MenuItem value="14d">Last 14 days</MenuItem>
      <MenuItem value="30d">Last 30 days</MenuItem>
      <MenuItem value="90d">Last 90 days</MenuItem>
      <MenuItem value="mtd">Month to date (MTD)</MenuItem>
      <MenuItem value="last_month">Last month</MenuItem>
      <MenuItem value="qtd">Quarter to date (QTD)</MenuItem>
      <MenuItem value="ytd">Year to date (YTD)</MenuItem>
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
