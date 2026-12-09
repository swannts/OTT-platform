import dayjs from 'dayjs';
import { Controller, useFormContext } from 'react-hook-form';

import { DatePicker } from '@mui/x-date-pickers/DatePicker';
import { DateTimePicker } from '@mui/x-date-pickers/DateTimePicker';
import { MobileDateTimePicker } from '@mui/x-date-pickers/MobileDateTimePicker';

import { formatStr } from 'src/utils/format-time';

// ----------------------------------------------------------------------

function parseDayjsValue(value) {
  if (!value) return null;
  const parsed = dayjs(value);
  return parsed.isValid() ? parsed : null;
}

function formatDayjsOutput(newValue, valueFormat) {
  if (!newValue || !dayjs(newValue).isValid()) return '';
  return valueFormat ? dayjs(newValue).format(valueFormat) : dayjs(newValue).format();
}

export function RHFDatePicker({
  name,
  slotProps,
  size,
  fullWidth = true,
  valueFormat,
  onValueChange,
  ...other
}) {
  const { control } = useFormContext();

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState: { error } }) => (
        <DatePicker
          {...field}
          value={parseDayjsValue(field.value)}
          onChange={(newValue) => {
            const formatted = formatDayjsOutput(newValue, valueFormat);
            field.onChange(formatted);
            onValueChange?.(formatted);
          }}
          format={formatStr.split.date}
          slotProps={{
            ...slotProps,
            actionBar: {
              actions: ['clear', 'today', 'accept'],
              ...slotProps?.actionBar,
            },
            textField: {
              fullWidth,
              size,
              error: !!error,
              helperText: error?.message ?? slotProps?.textField?.helperText,
              ...slotProps?.textField,
            },
          }}
          {...other}
        />
      )}
    />
  );
}

// ----------------------------------------------------------------------

export function RHFDateTimePicker({
  name,
  slotProps,
  size,
  fullWidth = true,
  valueFormat = 'YYYY-MM-DDTHH:mm',
  onValueChange,
  ...other
}) {
  const { control } = useFormContext();

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState: { error } }) => (
        <DateTimePicker
          {...field}
          value={parseDayjsValue(field.value)}
          onChange={(newValue) => {
            const formatted = formatDayjsOutput(newValue, valueFormat);
            field.onChange(formatted);
            onValueChange?.(formatted);
          }}
          format={formatStr.split.dateTime}
          slotProps={{
            ...slotProps,
            actionBar: {
              actions: ['clear', 'today', 'accept'],
              ...slotProps?.actionBar,
            },
            textField: {
              fullWidth,
              size,
              error: !!error,
              helperText: error?.message ?? slotProps?.textField?.helperText,
              ...slotProps?.textField,
            },
          }}
          {...other}
        />
      )}
    />
  );
}

// ----------------------------------------------------------------------

export function RHFMobileDateTimePicker({
  name,
  slotProps,
  size,
  fullWidth = true,
  valueFormat,
  onValueChange,
  ...other
}) {
  const { control } = useFormContext();

  return (
    <Controller
      name={name}
      control={control}
      render={({ field, fieldState: { error } }) => (
        <MobileDateTimePicker
          {...field}
          value={parseDayjsValue(field.value)}
          onChange={(newValue) => {
            const formatted = formatDayjsOutput(newValue, valueFormat);
            field.onChange(formatted);
            onValueChange?.(formatted);
          }}
          format={formatStr.split.dateTime}
          slotProps={{
            ...slotProps,
            textField: {
              fullWidth,
              size,
              error: !!error,
              helperText: error?.message ?? slotProps?.textField?.helperText,
              ...slotProps?.textField,
            },
          }}
          {...other}
        />
      )}
    />
  );
}
