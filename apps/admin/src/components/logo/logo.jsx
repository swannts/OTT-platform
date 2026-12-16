'use client';

import { useState, forwardRef, useSyncExternalStore } from 'react';

import Box from '@mui/material/Box';
import NoSsr from '@mui/material/NoSsr';
import { useTheme } from '@mui/material/styles';
import Typography from '@mui/material/Typography';

import { CONFIG } from 'src/config-global';
import { RouterLink } from 'src/routes/components';

import { logoClasses } from './classes';

// ----------------------------------------------------------------------

const noopSubscribe = () => () => {};

function getPrefersReducedMotion() {
  try {
    return Boolean(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches);
  } catch {
    return false;
  }
}

export const Logo = forwardRef(
  (
    {
      width = 44,
      height = 36,
      disableLink = false,
      showName = true,
      className,
      href = '/',
      sx,
      ...other
    },
    ref
  ) => {
    const theme = useTheme();
    const isDark = theme.palette.mode === 'dark';
    const prefersReducedMotion = useSyncExternalStore(
      noopSubscribe,
      getPrefersReducedMotion,
      () => false
    );
    const [videoFailed, setVideoFailed] = useState(false);

    const media =
      prefersReducedMotion || videoFailed ? (
        <Box
          component="img"
          src={`${CONFIG.site.basePath}/branding/tihd-monogram.png`}
          alt={CONFIG.site.name || 'tihd.tv Admin'}
          sx={{
            width,
            height,
            objectFit: 'contain',
            display: 'block',
          }}
        />
      ) : (
        <Box
          sx={{
            width,
            height,
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
            borderRadius: isDark ? 0 : 1.25,
            overflow: 'hidden',
            bgcolor: isDark ? 'transparent' : '#090B0D',
            border: isDark ? 'none' : '1px solid rgba(229, 180, 95, 0.28)',
            px: isDark ? 0 : 0.5,
            py: isDark ? 0 : 0.25,
          }}
        >
          <video
            src={`${CONFIG.site.basePath || ''}/branding/tihd-loader.mp4`}
            poster={`${CONFIG.site.basePath || ''}/branding/tihd-monogram.png`}
            autoPlay
            muted
            loop
            playsInline
            preload="auto"
            onError={() => setVideoFailed(true)}
            aria-label={CONFIG.site.name || 'tihd.tv Admin'}
            style={{
              width: '100%',
              height: '100%',
              objectFit: 'contain',
              display: 'block',
              mixBlendMode: 'screen',
            }}
          />
        </Box>
      );

    return (
      <NoSsr
        fallback={
          <Box
            width={showName ? 'auto' : width}
            height={height}
            className={logoClasses.root.concat(className ? ` ${className}` : '')}
            sx={{
              flexShrink: 0,
              display: 'inline-flex',
              alignItems: 'center',
              gap: 1.25,
              verticalAlign: 'middle',
              ...sx,
            }}
          />
        }
      >
        <Box
          ref={ref}
          component={RouterLink}
          href={href}
          className={logoClasses.root.concat(className ? ` ${className}` : '')}
          aria-label={CONFIG.site.name || 'tihd.tv Admin'}
          sx={{
            flexShrink: 0,
            display: 'inline-flex',
            alignItems: 'center',
            gap: 1.25,
            height,
            textDecoration: 'none',
            verticalAlign: 'middle',
            ...(disableLink && { pointerEvents: 'none' }),
            ...sx,
          }}
          {...other}
        >
          {media}
          {showName && (
            <Typography
              component="span"
              variant="subtitle1"
              sx={{
                fontWeight: 700,
                letterSpacing: '-0.02em',
                color: 'text.primary',
                lineHeight: 1,
                whiteSpace: 'nowrap',
              }}
            >
              tihd.tv
            </Typography>
          )}
        </Box>
      </NoSsr>
    );
  }
);
Logo.displayName = 'Logo';
