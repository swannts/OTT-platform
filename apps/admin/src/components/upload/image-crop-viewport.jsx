'use client';

import { useEffect, useRef, useState } from 'react';
import Box from '@mui/material/Box';
import Typography from '@mui/material/Typography';

const clamp = (value) => Math.min(100, Math.max(0, value));

export function getCropCanvasSource(source) {
  if (!source || typeof window === 'undefined') return source;

  try {
    const imageUrl = new URL(source, window.location.href);
    if (imageUrl.origin === window.location.origin || !imageUrl.pathname.startsWith('/storage/')) return source;
    return `/api/admin/crop-source?path=${encodeURIComponent(imageUrl.pathname)}`;
  } catch {
    return source;
  }
}

export function ImageCropViewport({ source, aspectRatio, zoom, focus, onFocusChange, disabled = false }) {
  const frameRef = useRef(null);
  const dragRef = useRef(null);
  const [size, setSize] = useState({ width: 0, height: 0 });
  const [imageSize, setImageSize] = useState({ width: 0, height: 0 });
  const [dragging, setDragging] = useState(false);
  const ratio = aspectRatio || (imageSize.width && imageSize.height ? imageSize.width / imageSize.height : 16 / 10);
  const scale = size.width && size.height && imageSize.width && imageSize.height
    ? Math.max(size.width / imageSize.width, size.height / imageSize.height) * zoom
    : 0;
  const imageWidth = imageSize.width * scale;
  const imageHeight = imageSize.height * scale;
  const overflowX = Math.max(0, imageWidth - size.width);
  const overflowY = Math.max(0, imageHeight - size.height);

  useEffect(() => {
    const frame = frameRef.current;
    if (!frame) return undefined;
    const updateSize = () => {
      const rect = frame.getBoundingClientRect();
      setSize({ width: rect.width, height: rect.height });
    };
    updateSize();
    const observer = new ResizeObserver(updateSize);
    observer.observe(frame);
    return () => observer.disconnect();
  }, [ratio]);

  const startDrag = (event) => {
    if (disabled || !size.width || !size.height) return;
    event.preventDefault();
    event.currentTarget.setPointerCapture(event.pointerId);
    dragRef.current = { pointerId: event.pointerId, x: event.clientX, y: event.clientY, focus, overflowX, overflowY };
    setDragging(true);
  };

  const moveDrag = (event) => {
    const drag = dragRef.current;
    if (!drag || drag.pointerId !== event.pointerId) return;
    const x = drag.overflowX > 0 ? clamp(drag.focus[0] - ((event.clientX - drag.x) / drag.overflowX) * 100) : 50;
    const y = drag.overflowY > 0 ? clamp(drag.focus[1] - ((event.clientY - drag.y) / drag.overflowY) * 100) : 50;
    onFocusChange([x, y]);
  };

  const stopDrag = () => { dragRef.current = null; setDragging(false); };
  const frameWidth = Math.min(560, 340 * ratio);

  return (
    <Box>
      <Box
        ref={frameRef}
        onPointerDown={startDrag}
        onPointerMove={moveDrag}
        onPointerUp={stopDrag}
        onPointerCancel={stopDrag}
        sx={{
          position: 'relative', width: frameWidth, maxWidth: '100%', aspectRatio: `${ratio}`,
          mx: 'auto', overflow: 'hidden', bgcolor: 'grey.900', borderRadius: 2, touchAction: 'none',
          cursor: disabled ? 'default' : dragging ? 'grabbing' : 'grab', userSelect: 'none',
        }}
      >
        <Box
          component="img"
          src={source}
          alt="Image crop preview"
          draggable={false}
          onLoad={(event) => setImageSize({ width: event.currentTarget.naturalWidth, height: event.currentTarget.naturalHeight })}
          sx={{
            position: 'absolute', maxWidth: 'none', maxHeight: 'none', pointerEvents: 'none', userSelect: 'none',
            width: imageWidth || '100%', height: imageHeight || '100%',
            left: overflowX ? -(overflowX * focus[0] / 100) : 0,
            top: overflowY ? -(overflowY * focus[1] / 100) : 0,
            objectFit: imageWidth ? 'fill' : 'cover',
          }}
        />
        <Box aria-hidden="true" sx={{ position: 'absolute', inset: 0, pointerEvents: 'none', border: '1px solid rgba(255,255,255,.82)', backgroundImage: 'linear-gradient(to right, transparent 33.2%, rgba(255,255,255,.28) 33.4%, transparent 33.7%, transparent 66.4%, rgba(255,255,255,.28) 66.6%, transparent 66.9%), linear-gradient(to bottom, transparent 33.2%, rgba(255,255,255,.28) 33.4%, transparent 33.7%, transparent 66.4%, rgba(255,255,255,.28) 66.6%, transparent 66.9%)' }} />
      </Box>
      <Typography variant="caption" color="text.secondary" sx={{ display: 'block', textAlign: 'center', mt: 0.75 }}>
        Drag the image inside the frame to adjust its position.
      </Typography>
    </Box>
  );
}
