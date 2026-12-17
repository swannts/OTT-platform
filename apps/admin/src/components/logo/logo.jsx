'use client';

import { useState, forwardRef, useSyncExternalStore } from 'react';

import Box from '@mui/material/Box';
import NoSsr from '@mui/material/NoSsr';
import { useTheme, keyframes } from '@mui/material/styles';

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

const goldPulse = keyframes`
  0%, 100% {
    transform: scale(1);
    filter: drop-shadow(0 1px 2px rgba(15, 23, 42, 0.18)) brightness(1);
  }
  50% {
    transform: scale(1.045);
    filter: drop-shadow(0 2px 6px rgba(180, 130, 40, 0.36)) brightness(1.06);
  }
`;

export const Logo = forwardRef(
  (
    {
      width = 44,
      height = 36,
      disableLink = false,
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
      !isDark || prefersReducedMotion || videoFailed ? (
        <Box
          component="img"
          src={`${CONFIG.site.basePath || ''}/branding/tihd-monogram.png`}
          alt={CONFIG.site.name || 'tihd.tv Admin'}
          sx={{
            width,
            height,
            objectFit: 'contain',
            display: 'block',
            filter: 'drop-shadow(0 1px 2px rgba(15, 23, 42, 0.18))',
            ...(!prefersReducedMotion && {
              animation: `${goldPulse} 3.2s ease-in-out infinite`,
            }),
          }}
        />
      ) : (
        <Box
          onContextMenu={(e) => e.preventDefault()}
          sx={{
            width,
            height,
            display: 'inline-flex',
            alignItems: 'center',
            justifyContent: 'center',
            overflow: 'hidden',
            userSelect: 'none',
          }}
        >
          <video
            src={`${CONFIG.site.basePath || ''}/branding/tihd-loader.mp4`}
            poster={`${CONFIG.site.basePath || ''}/branding/tihd-monogram.png`}
            autoPlay
            muted
            loop
            playsInline
            disablePictureInPicture
            disableRemotePlayback
            controlsList="nodownload noplaybackrate noremoteplayback"
            preload="auto"
            onError={() => setVideoFailed(true)}
            aria-label={CONFIG.site.name || 'tihd.tv Admin'}
            style={{
              width: '100%',
              height: '100%',
              objectFit: 'contain',
              display: 'block',
              mixBlendMode: 'screen',
              pointerEvents: 'none',
              userSelect: 'none',
            }}
          />
        </Box>
      );

    return (
      <NoSsr
        fallback={
        <Box
          width={width}
          height={height}
          className={logoClasses.root.concat(className ? ` ${className}` : '')}
          sx={{
            flexShrink: 0,
            display: 'inline-flex',
            alignItems: 'center',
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
          height,
          textDecoration: 'none',
          verticalAlign: 'middle',
          ...(disableLink && { pointerEvents: 'none' }),
          ...sx,
        }}
        {...other}
      >
        {media}
      </Box>
      </NoSsr>
    );
  }
);
Logo.displayName = 'Logo';
