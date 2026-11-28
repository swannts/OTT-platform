'use client';

import { useCallback, useMemo, useState } from 'react';
import { useDropzone } from 'react-dropzone';

import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Dialog from '@mui/material/Dialog';
import DialogActions from '@mui/material/DialogActions';
import DialogContent from '@mui/material/DialogContent';
import DialogTitle from '@mui/material/DialogTitle';
import IconButton from '@mui/material/IconButton';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { Iconify } from 'src/components/iconify';
import { UploadIllustration } from 'src/assets/illustrations';

function formatSize(size) {
  if (size < 1024) return `${size} B`;
  if (size < 1024 ** 2) return `${(size / 1024).toFixed(1)} KB`;
  if (size < 1024 ** 3) return `${(size / 1024 ** 2).toFixed(1)} MB`;
  return `${(size / 1024 ** 3).toFixed(2)} GB`;
}

export function AddFilesDialog({
  open,
  onClose,
  onUpload,
  accept,
  multiple = false,
  maxFiles,
  maxSize,
  disabled = false,
  title = 'Add files',
  description = 'Drag files here, or browse your device.',
  uploadLabel = 'Upload',
}) {
  const [files, setFiles] = useState([]);
  const [rejection, setRejection] = useState('');
  const fileLimit = maxFiles || (multiple ? 20 : 1);
  const handleDrop = useCallback((accepted, rejected) => {
    setRejection(rejected.length ? rejected[0].errors[0]?.message || 'One or more files could not be added.' : '');
    setFiles((current) => {
      const next = multiple ? [...current, ...accepted] : accepted.slice(0, 1);
      return next.slice(0, fileLimit);
    });
  }, [fileLimit, multiple]);
  const { getRootProps, getInputProps, isDragActive, isDragReject, open: browse } = useDropzone({
    onDrop: handleDrop,
    accept,
    multiple,
    maxFiles: fileLimit,
    maxSize,
    disabled,
    noClick: true,
    noKeyboard: true,
  });
  const totalSize = useMemo(() => files.reduce((total, file) => total + file.size, 0), [files]);

  const close = () => {
    if (disabled) return;
    setFiles([]);
    setRejection('');
    onClose?.();
  };

  const submit = async () => {
    if (!files.length || disabled) return;
    try {
      await onUpload?.(files);
      setFiles([]);
      setRejection('');
      onClose?.();
    } catch (error) {
      setRejection(error?.message || 'The files could not be uploaded. Try again.');
    }
  };

  return (
    <Dialog open={open} onClose={close} fullWidth maxWidth="sm" PaperProps={{ sx: { borderRadius: 3 } }}>
      <DialogTitle sx={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', pb: 1.5 }}>
        {title}
        <IconButton aria-label="Close" onClick={close} disabled={disabled} size="small"><Iconify icon="eva:close-fill" /></IconButton>
      </DialogTitle>
      <DialogContent>
        <Stack spacing={1.5}>
          <Box
            {...getRootProps()}
            onClick={browse}
            sx={{
              minHeight: 280, p: 3, display: 'flex', flexDirection: 'column', alignItems: 'center', justifyContent: 'center',
              textAlign: 'center', border: '1px dashed', borderColor: isDragReject ? 'error.main' : isDragActive ? 'primary.main' : 'divider',
              borderRadius: 2, bgcolor: isDragActive ? 'action.hover' : 'background.neutral', cursor: disabled ? 'default' : 'pointer',
              transition: 'background-color 150ms ease, border-color 150ms ease',
            }}
          >
            <input {...getInputProps()} />
            <UploadIllustration hideBackground sx={{ width: 168, height: 132, mb: 1.25 }} />
            <Typography variant="h6" color="text.secondary">{isDragActive ? 'Drop files to add them' : 'Drop or select files'}</Typography>
            <Typography variant="body2" color="text.secondary" sx={{ mt: 0.75 }}>
              Drag files here, or <Button color="success" size="small" onClick={(event) => { event.stopPropagation(); browse(); }} sx={{ minWidth: 0, p: 0, typography: 'body2', textDecoration: 'underline', verticalAlign: 'baseline' }}>browse</Button> your device.
            </Typography>
            {description && <Typography variant="caption" color="text.secondary" sx={{ mt: 0.5 }}>{description}</Typography>}
          </Box>
          {rejection && <Typography role="alert" variant="body2" color="error.main">{rejection}</Typography>}
          {!!files.length && (
            <Stack spacing={0.75}>
              <Typography variant="caption" color="text.secondary">{files.length} {files.length === 1 ? 'file' : 'files'} · {formatSize(totalSize)}</Typography>
              {files.map((file, index) => (
                <Stack key={`${file.name}-${file.lastModified}-${index}`} direction="row" alignItems="center" spacing={1} sx={{ p: 1, border: 1, borderColor: 'divider', borderRadius: 1.5 }}>
                  <Iconify icon="solar:document-bold-duotone" width={24} sx={{ color: 'primary.main' }} />
                  <Box sx={{ flex: 1, minWidth: 0 }}><Typography variant="body2" noWrap>{file.name}</Typography><Typography variant="caption" color="text.secondary">{formatSize(file.size)}</Typography></Box>
                  <IconButton size="small" aria-label={`Remove ${file.name}`} onClick={() => setFiles((current) => current.filter((_, fileIndex) => fileIndex !== index))}><Iconify icon="eva:close-fill" /></IconButton>
                </Stack>
              ))}
            </Stack>
          )}
        </Stack>
      </DialogContent>
      <DialogActions sx={{ px: 3, pb: 2.5 }}>
        <Button onClick={close} disabled={disabled}>Cancel</Button>
        <Button variant="contained" startIcon={<Iconify icon="eva:cloud-upload-fill" />} onClick={submit} disabled={!files.length || disabled}>{uploadLabel}</Button>
      </DialogActions>
    </Dialog>
  );
}
