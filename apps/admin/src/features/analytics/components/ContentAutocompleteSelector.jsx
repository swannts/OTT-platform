'use client';

import { useEffect, useMemo, useState } from 'react';
import { Autocomplete, Avatar, Box, Stack, TextField, Typography } from '@mui/material';
import { useAppDispatch } from 'src/store/hooks';
import { searchAnalyticsContent } from 'src/store/slices/analyticsSlice';

const optionKey = (item) =>
  item ? `${item.content_type || ''}:${String(item.content_id ?? '')}` : '';

export function ContentAutocompleteSelector({
  value,
  contentType,
  label = 'Select Content Title',
  onChange,
  sx,
}) {
  const dispatch = useAppDispatch();
  const [searchQuery, setSearchQuery] = useState('');
  const [options, setOptions] = useState([]);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    let active = true;
    const timer = setTimeout(async () => {
      setLoading(true);
      try {
        const res = await dispatch(searchAnalyticsContent({
          q: searchQuery || undefined,
          content_type: contentType || undefined,
          limit: 20,
        })).unwrap();
        if (active) setOptions(Array.isArray(res) ? res : []);
      } catch {
        if (active) setOptions([]);
      } finally {
        if (active) setLoading(false);
      }
    }, 250);
    return () => {
      active = false;
      clearTimeout(timer);
    };
  }, [dispatch, searchQuery, contentType]);

  const mergedOptions = useMemo(() => {
    if (!value) return options;
    const selectedKey = optionKey(value);
    const exists = options.some((opt) => optionKey(opt) === selectedKey);
    return exists ? options : [value, ...options];
  }, [options, value]);

  return (
    <Autocomplete
      size="small"
      sx={{ flex: '1 1 220px', minWidth: { xs: '100%', sm: 220 }, maxWidth: { md: 320 }, ...sx }}
      options={mergedOptions}
      loading={loading}
      value={value || null}
      onChange={(_, next) => onChange(next)}
      onInputChange={(_, nextInput, reason) => {
        if (reason === 'input' || reason === 'clear') {
          setSearchQuery(nextInput);
        }
      }}
      getOptionLabel={(opt) => (opt?.title ? opt.title : '')}
      isOptionEqualToValue={(opt, val) =>
        opt?.content_type === val?.content_type && String(opt?.content_id) === String(val?.content_id)
      }
      renderOption={(props, option) => (
        <Box component="li" {...props} key={optionKey(option)}>
          <Stack direction="row" spacing={1.25} alignItems="center">
            <Avatar
              variant="rounded"
              src={option.poster_url || undefined}
              sx={{ width: 28, height: 36 }}
            >
              {String(option.title || '?').slice(0, 1)}
            </Avatar>
            <Box>
              <Typography variant="body2">{option.title}</Typography>
              <Typography variant="caption" color="text.secondary">
                {option.content_type} · #{option.content_id}
              </Typography>
            </Box>
          </Stack>
        </Box>
      )}
      renderInput={(params) => <TextField {...params} label={label} placeholder="Search title..." />}
    />
  );
}
