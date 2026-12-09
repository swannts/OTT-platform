'use client';

import { useEffect, useState } from 'react';
import { Autocomplete, Avatar, Box, Stack, TextField, Typography } from '@mui/material';
import { analyticsHubApi } from '../analyticsHub.api';

export function ContentAutocompleteSelector({
  value,
  contentType,
  label = 'Select Content Title',
  onChange,
  sx,
}) {
  const [inputValue, setInputValue] = useState('');
  const [options, setOptions] = useState([]);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    let active = true;
    const timer = setTimeout(async () => {
      setLoading(true);
      try {
        const res = await analyticsHubApi.contentSearch({
          q: inputValue || undefined,
          content_type: contentType || undefined,
          limit: 20,
        });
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
  }, [inputValue, contentType]);

  return (
    <Autocomplete
      size="small"
      sx={{ minWidth: 280, ...sx }}
      options={options}
      loading={loading}
      value={value || null}
      onChange={(_, next) => onChange(next)}
      inputValue={inputValue}
      onInputChange={(_, nextInput) => setInputValue(nextInput)}
      getOptionLabel={(opt) => (opt ? `${opt.title} (${opt.content_type} #${opt.content_id})` : '')}
      isOptionEqualToValue={(opt, val) =>
        opt?.content_type === val?.content_type && Number(opt?.content_id) === Number(val?.content_id)
      }
      renderOption={(props, option) => (
        <Box component="li" {...props} key={`${option.content_type}:${option.content_id}`}>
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
