import { useState, useEffect } from 'react';
import { useDropzone } from 'react-dropzone';

import Box from '@mui/material/Box';
import IconButton from '@mui/material/IconButton';
import Typography from '@mui/material/Typography';

import { varAlpha } from 'src/theme/styles';

import { Image } from '../image';
import { Iconify } from '../iconify';
import { RejectionFiles } from './components/rejection-files';
import { AddFilesDialog } from './add-files-dialog';

// ----------------------------------------------------------------------

export function UploadAvatar({ sx, error, value, disabled, helperText, onDelete, ...other }) {
  const [dialogOpen, setDialogOpen] = useState(false);
  const { getRootProps, getInputProps, isDragActive, isDragReject, fileRejections } = useDropzone({
    multiple: false,
    disabled,
    noClick: true,
    accept: { 'image/*': [] },
    ...other,
  });

  const hasFile = !!value;

  const hasError = isDragReject || !!error;

  const [preview, setPreview] = useState('');

  useEffect(() => {
    let previewUrl;
    const frame = window.requestAnimationFrame(() => {
      if (typeof value === 'string') {
        setPreview(value);
      } else if (value instanceof File) {
        previewUrl = URL.createObjectURL(value);
        setPreview(previewUrl);
      } else {
        setPreview('');
      }
    });

    return () => {
      window.cancelAnimationFrame(frame);
      if (previewUrl) URL.revokeObjectURL(previewUrl);
    };
  }, [value]);

  const renderPreview = hasFile && (
    <Image alt="avatar" src={preview} sx={{ width: 1, height: 1, borderRadius: '50%' }} />
  );

  const renderPlaceholder = (
    <Box
      className="upload-placeholder"
      sx={{
        top: 0,
        gap: 1,
        left: 0,
        width: 1,
        height: 1,
        zIndex: 9,
        display: 'flex',
        borderRadius: '50%',
        position: 'absolute',
        alignItems: 'center',
        color: 'text.disabled',
        flexDirection: 'column',
        justifyContent: 'center',
        bgcolor: (theme) => varAlpha(theme.vars.palette.grey['500Channel'], 0.08),
        transition: (theme) =>
          theme.transitions.create(['opacity'], { duration: theme.transitions.duration.shorter }),
        '&:hover': { opacity: 0.72 },
        ...(hasError && {
          color: 'error.main',
          bgcolor: (theme) => varAlpha(theme.vars.palette.error.mainChannel, 0.08),
        }),
        ...(hasFile && {
          zIndex: 9,
          opacity: 0,
          color: 'common.white',
          bgcolor: (theme) => varAlpha(theme.vars.palette.grey['900Channel'], 0.64),
        }),
      }}
    >
      <Iconify icon="solar:camera-add-bold" width={32} />

      <Typography variant="caption">{hasFile ? 'Update photo' : 'Upload photo'}</Typography>
    </Box>
  );

  const renderContent = (
    <Box
      sx={{
        width: 1,
        height: 1,
        overflow: 'hidden',
        borderRadius: '50%',
        position: 'relative',
      }}
    >
      {renderPreview}
      {renderPlaceholder}
    </Box>
  );

  return (
    <>
      <Box
        {...getRootProps()}
        onClick={() => !disabled && setDialogOpen(true)}
        sx={{
          p: 1,
          m: 'auto',
          width: 144,
          height: 144,
          cursor: 'pointer',
          overflow: 'hidden',
          borderRadius: '50%',
          border: (theme) => `1px dashed ${varAlpha(theme.vars.palette.grey['500Channel'], 0.2)}`,
          ...(isDragActive && { opacity: 0.72 }),
          ...(disabled && { opacity: 0.48, pointerEvents: 'none' }),
          ...(hasError && { borderColor: 'error.main' }),
          ...(hasFile && {
            ...(hasError && {
              bgcolor: (theme) => varAlpha(theme.vars.palette.error.mainChannel, 0.08),
            }),
            '&:hover .upload-placeholder': { opacity: 1 },
          }),
          ...sx,
        }}
      >
        <input {...getInputProps()} />

        {renderContent}
        {hasFile && onDelete && (
          <IconButton
            aria-label="Remove profile photo"
            disabled={disabled}
            onClick={(event) => {
              event.preventDefault();
              event.stopPropagation();
              onDelete();
            }}
            size="small"
            sx={{
              position: 'absolute',
              top: 8,
              right: 8,
              zIndex: 10,
              color: 'common.white',
              bgcolor: 'rgba(22, 28, 36, 0.72)',
              '&:hover': { bgcolor: 'rgba(22, 28, 36, 0.9)' },
            }}
          >
            <Iconify icon="mingcute:close-line" width={18} />
          </IconButton>
        )}
      </Box>

      {helperText && helperText}

      <RejectionFiles files={fileRejections} />
      <AddFilesDialog
        open={dialogOpen}
        onClose={() => setDialogOpen(false)}
        onUpload={(files) => other.onDrop?.(files, [])}
        accept={other.accept || { 'image/*': [] }}
        maxSize={other.maxSize}
        title="Add profile photo"
        description="Choose an image for the profile photo."
        uploadLabel="Use this photo"
      />
    </>
  );
}
