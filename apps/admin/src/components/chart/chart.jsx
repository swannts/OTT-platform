import { useMemo } from 'react';
import dynamic from 'next/dynamic';

import Box from '@mui/material/Box';

import { withLoadingProps } from 'src/utils/with-loading-props';

import { ChartLoading } from './chart-loading';

// ApexCharts mutates series/options objects in-place (e.g. assigning `group`),
// which throws on Immer-frozen Redux state objects. Clone plain structures
// while preserving function callbacks (such as tooltip/axis formatters).
function cloneMutable(value) {
  if (value === null || typeof value !== 'object') {
    return value;
  }
  if (Array.isArray(value)) {
    return value.map(cloneMutable);
  }
  if (value instanceof Date) {
    return new Date(value.getTime());
  }
  const proto = Object.getPrototypeOf(value);
  if (proto !== Object.prototype && proto !== null) {
    return value;
  }
  const copy = {};
  Object.keys(value).forEach((key) => {
    copy[key] = cloneMutable(value[key]);
  });
  return copy;
}

const ApexChart = withLoadingProps((props) =>
  dynamic(() => import('react-apexcharts').then((mod) => mod.default), {
    ssr: false,
    loading: () => {
      const { loading, type } = props();

      return loading?.disabled ? null : <ChartLoading type={type} sx={loading?.sx} />;
    },
  })
);

// ----------------------------------------------------------------------

export function Chart({
  sx,
  type,
  series,
  height,
  options,
  loadingProps,
  width = '100%',
  ...other
}) {
  const mutableSeries = useMemo(() => cloneMutable(series), [series]);
  const mutableOptions = useMemo(() => cloneMutable(options), [options]);

  return (
    <Box
      dir="ltr"
      sx={{
        width,
        height,
        flexShrink: 0,
        borderRadius: 1.5,
        position: 'relative',
        ...sx,
      }}
      {...other}
    >
      <ApexChart
        type={type}
        series={mutableSeries}
        options={mutableOptions}
        width="100%"
        height="100%"
        loading={loadingProps}
      />
    </Box>
  );
}
