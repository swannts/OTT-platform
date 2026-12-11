'use client';

import Box from '@mui/material/Box';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import Skeleton from '@mui/material/Skeleton';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableContainer from '@mui/material/TableContainer';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import Grid from '@mui/material/Unstable_Grid2';

// ----------------------------------------------------------------------

const CELL_WIDTHS = ['68%', '54%', '46%', '60%', '50%', '42%', '58%', '48%'];

export function TableSkeletonRows({
  columns = 5,
  rows = 6,
  hasAvatar = false,
  hasAction = true,
  statusCol = -1,
}) {
  const effectiveStatusCol = statusCol >= 0 ? statusCol : columns >= 4 ? columns - 2 : -1;

  return Array.from({ length: rows }).map((_, rowIdx) => (
    <TableRow key={`skeleton-row-${rowIdx}`}>
      {Array.from({ length: columns }).map((__, colIdx) => {
        const isFirst = colIdx === 0;
        const isLast = colIdx === columns - 1;

        if (isFirst) {
          return (
            <TableCell key={`sk-${rowIdx}-${colIdx}`} sx={{ py: 1.5 }}>
              <Stack direction="row" spacing={1.5} alignItems="center">
                {hasAvatar && (
                  <Skeleton variant="rounded" width={36} height={36} sx={{ borderRadius: 1, flexShrink: 0 }} />
                )}
                <Box sx={{ flex: 1, minWidth: 100 }}>
                  <Skeleton variant="text" width={`${62 + ((rowIdx * 9) % 24)}%`} height={18} />
                  <Skeleton variant="text" width={`${38 + ((rowIdx * 7) % 20)}%`} height={13} sx={{ mt: 0.25 }} />
                </Box>
              </Stack>
            </TableCell>
          );
        }

        if (isLast && hasAction) {
          return (
            <TableCell key={`sk-${rowIdx}-${colIdx}`} align="right" sx={{ py: 1.5 }}>
              <Stack direction="row" spacing={0.75} justifyContent="flex-end">
                <Skeleton variant="rounded" width={64} height={28} sx={{ borderRadius: 1 }} />
                <Skeleton variant="rounded" width={54} height={28} sx={{ borderRadius: 1 }} />
              </Stack>
            </TableCell>
          );
        }

        if (colIdx === effectiveStatusCol) {
          return (
            <TableCell key={`sk-${rowIdx}-${colIdx}`} sx={{ py: 1.5 }}>
              <Skeleton variant="rounded" width={76} height={24} sx={{ borderRadius: 1.5 }} />
            </TableCell>
          );
        }

        return (
          <TableCell key={`sk-${rowIdx}-${colIdx}`} sx={{ py: 1.5 }}>
            <Skeleton
              variant="text"
              width={CELL_WIDTHS[(rowIdx + colIdx) % CELL_WIDTHS.length]}
              height={16}
            />
          </TableCell>
        );
      })}
    </TableRow>
  ));
}

// ----------------------------------------------------------------------

export function KpiRowSkeleton({ count = 4, sparkline = false }) {
  const mdCols = count === 3 ? 4 : count === 2 ? 6 : 3;

  return (
    <Grid container spacing={2}>
      {Array.from({ length: count }).map((_, idx) => (
        <Grid key={`kpi-sk-${idx}`} xs={12} sm={6} md={mdCols} sx={{ display: 'flex' }}>
          <Card
            sx={{
              flex: 1,
              width: '100%',
              minHeight: sparkline ? 156 : 104,
              borderRadius: 2,
              border: (theme) => `1px solid ${theme.vars.palette.divider}`,
              boxShadow: 'none',
            }}
          >
            <CardContent sx={{ p: 2.25, '&:last-child': { pb: 2.25 } }}>
              <Stack direction="row" spacing={0.75} alignItems="center">
                <Skeleton variant="circular" width={8} height={8} />
                <Skeleton variant="text" width="58%" height={16} />
              </Stack>
              <Skeleton variant="text" width="44%" height={36} sx={{ mt: 1 }} />
              {sparkline && (
                <Skeleton variant="rounded" width="100%" height={36} sx={{ mt: 1.25, borderRadius: 1 }} />
              )}
            </CardContent>
          </Card>
        </Grid>
      ))}
    </Grid>
  );
}

// ----------------------------------------------------------------------

export function ChartCardSkeleton({ height = 240 }) {
  return (
    <Card
      sx={{
        borderRadius: 2,
        border: (theme) => `1px solid ${theme.vars.palette.divider}`,
        boxShadow: 'none',
      }}
    >
      <CardContent sx={{ p: 2.5 }}>
        <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 2 }}>
          <Box sx={{ width: '45%' }}>
            <Skeleton variant="text" width="75%" height={22} />
            <Skeleton variant="text" width="50%" height={14} />
          </Box>
          <Stack direction="row" spacing={0.75}>
            <Skeleton variant="rounded" width={52} height={28} sx={{ borderRadius: 1 }} />
            <Skeleton variant="rounded" width={52} height={28} sx={{ borderRadius: 1 }} />
          </Stack>
        </Stack>
        <Skeleton variant="rounded" width="100%" height={height} sx={{ borderRadius: 1.5 }} />
      </CardContent>
    </Card>
  );
}

// ----------------------------------------------------------------------

export function SectionSnapshotSkeleton({ kpis = 4, charts = 2, chartHeight = 220 }) {
  return (
    <Stack spacing={2}>
      <KpiRowSkeleton count={kpis} />
      {charts > 0 && (
        <Grid container spacing={2}>
          {Array.from({ length: charts }).map((_, idx) => (
            <Grid key={`snap-chart-sk-${idx}`} xs={12} md={charts === 1 ? 12 : 6}>
              <ChartCardSkeleton height={chartHeight} />
            </Grid>
          ))}
        </Grid>
      )}
    </Stack>
  );
}

// ----------------------------------------------------------------------

export function CardGridSkeleton({ count = 6, md = 4, height = 160 }) {
  return (
    <Grid container spacing={2}>
      {Array.from({ length: count }).map((_, idx) => (
        <Grid key={`card-grid-sk-${idx}`} xs={12} sm={6} md={md}>
          <Card
            sx={{
              height: '100%',
              minHeight: height,
              borderRadius: 2,
              border: (theme) => `1px solid ${theme.vars.palette.divider}`,
              boxShadow: 'none',
            }}
          >
            <CardContent sx={{ p: 2.5 }}>
              <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 1.5 }}>
                <Skeleton variant="text" width="58%" height={22} />
                <Skeleton variant="rounded" width={64} height={22} sx={{ borderRadius: 1.5 }} />
              </Stack>
              <Skeleton variant="text" width="85%" height={15} />
              <Skeleton variant="text" width="65%" height={15} sx={{ mt: 0.5 }} />
              <Stack direction="row" spacing={1} sx={{ mt: 2 }}>
                <Skeleton variant="rounded" width={72} height={28} sx={{ borderRadius: 1 }} />
                <Skeleton variant="rounded" width={64} height={28} sx={{ borderRadius: 1 }} />
              </Stack>
            </CardContent>
          </Card>
        </Grid>
      ))}
    </Grid>
  );
}

// ----------------------------------------------------------------------

export function DetailDrawerSkeleton({ kpis = 4, charts = 2 }) {
  return (
    <Stack spacing={2.5} sx={{ p: 0.5 }}>
      <KpiRowSkeleton count={kpis} />
      {Array.from({ length: charts }).map((_, idx) => (
        <ChartCardSkeleton key={`drawer-chart-sk-${idx}`} height={200} />
      ))}
    </Stack>
  );
}

// ----------------------------------------------------------------------

export function DashboardPageSkeleton() {
  return (
    <Box sx={{ p: { xs: 2, sm: 3, md: 4 }, maxWidth: 1536, mx: 'auto', width: '100%' }}>
      <Stack spacing={3}>
        {/* Page header */}
        <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={2}>
          <Box sx={{ width: { xs: '100%', sm: 360 } }}>
            <Skeleton variant="text" width="65%" height={34} />
            <Skeleton variant="text" width="90%" height={18} sx={{ mt: 0.5 }} />
          </Box>
          <Stack direction="row" spacing={1.25}>
            <Skeleton variant="rounded" width={120} height={38} sx={{ borderRadius: 1.25 }} />
            <Skeleton variant="rounded" width={140} height={38} sx={{ borderRadius: 1.25 }} />
          </Stack>
        </Stack>

        {/* KPI row */}
        <KpiRowSkeleton count={4} />

        {/* Filter bar */}
        <Card sx={{ p: 2, borderRadius: 2, border: (theme) => `1px solid ${theme.vars.palette.divider}`, boxShadow: 'none' }}>
          <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
            <Skeleton variant="rounded" width="100%" height={40} sx={{ maxWidth: { md: 320 }, borderRadius: 1 }} />
            <Skeleton variant="rounded" width={160} height={40} sx={{ borderRadius: 1 }} />
            <Skeleton variant="rounded" width={160} height={40} sx={{ borderRadius: 1 }} />
            <Skeleton variant="rounded" width={100} height={40} sx={{ borderRadius: 1 }} />
          </Stack>
        </Card>

        {/* Table card */}
        <Card sx={{ borderRadius: 2, border: (theme) => `1px solid ${theme.vars.palette.divider}`, boxShadow: 'none', overflow: 'hidden' }}>
          <TableContainer>
            <Table size="small">
              <TableHead>
                <TableRow>
                  {['28%', '16%', '14%', '16%', '26%'].map((w, idx) => (
                    <TableCell key={`hdr-${idx}`} sx={{ py: 1.5, width: w }}>
                      <Skeleton variant="text" width="60%" height={16} />
                    </TableCell>
                  ))}
                </TableRow>
              </TableHead>
              <TableBody>
                <TableSkeletonRows columns={5} rows={6} hasAvatar hasAction />
              </TableBody>
            </Table>
          </TableContainer>
        </Card>
      </Stack>
    </Box>
  );
}
