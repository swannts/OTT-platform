'use client';

import { useCallback, useEffect, useRef, useState } from 'react';
import { useForm } from 'react-hook-form';

import Alert from '@mui/material/Alert';
import Accordion from '@mui/material/Accordion';
import AccordionDetails from '@mui/material/AccordionDetails';
import AccordionSummary from '@mui/material/AccordionSummary';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardContent from '@mui/material/CardContent';
import LinearProgress from '@mui/material/LinearProgress';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import * as tus from 'tus-js-client';

import { Form, Field } from 'src/components/hook-form';
import { Iconify } from 'src/components/iconify';
import { AddFilesDialog } from 'src/components/upload/add-files-dialog';
import { StatusChip, ActionButton } from 'src/components/status';
import { useAppDispatch } from 'src/store/hooks';
import {
  beginMediaUpload,
  cancelMediaUpload,
  cancelMediaUploadBatchItem,
  completeMediaUpload,
  createMediaUploadBatch,
  failMediaUploadBatchItem,
  fetchMediaUploadBatches,
  uploadMediaChunk,
} from 'src/store/slices/mediaSlice';

const CATEGORIES = [
  ['movie', 'Movie'], ['episode', 'TV episode'], ['trailer', 'Trailer'], ['teaser', 'Teaser'],
  ['standalone_video', 'Standalone video'], ['promotional_video', 'Promotional video'], ['video', 'Other video'],
];

function formatBytes(value) {
  if (value < 1024) return `${value} B`;
  if (value < 1024 ** 2) return `${(value / 1024).toFixed(1)} KB`;
  if (value < 1024 ** 3) return `${(value / 1024 ** 2).toFixed(1)} MB`;
  return `${(value / 1024 ** 3).toFixed(2)} GB`;
}

async function hashChunk(blob) {
  const digest = await window.crypto.subtle.digest('SHA-256', await blob.arrayBuffer());
  return Array.from(new Uint8Array(digest), (byte) => byte.toString(16).padStart(2, '0')).join('');
}

function errorMessage(error) {
  if (typeof error === 'string') return error;
  return error?.response?.data?.data?.message || error?.response?.data?.message || error?.message || 'Upload failed.';
}

export function MediaUploadManager({ onCompleted, replacementAsset = null }) {
  const dispatch = useAppDispatch();
  const [items, setItems] = useState([]);
  const [dragOver, setDragOver] = useState(false);
  const [fileDialogOpen, setFileDialogOpen] = useState(false);
  const [notice, setNotice] = useState('');
  const [batchHistory, setBatchHistory] = useState([]);
  const [batchPage, setBatchPage] = useState(1);
  const [batchMeta, setBatchMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
  const uploadOptionsMethods = useForm({
    defaultValues: {
      category: replacementAsset?.category || 'video',
      concurrency: 2,
    },
  });
  const category = uploadOptionsMethods.watch('category');
  const concurrency = uploadOptionsMethods.watch('concurrency');
  const tasks = useRef(new Map());
  const queue = useRef([]);
  const active = useRef(0);
  const concurrencyRef = useRef(concurrency);
  const startQueueRef = useRef(null);
  useEffect(() => { concurrencyRef.current = concurrency; }, [concurrency]);
  const refreshBatchHistory = useCallback(async () => {
    try {
      const response = await dispatch(fetchMediaUploadBatches({ per_page: 8, page: batchPage })).unwrap();
      setBatchHistory(response.data?.data || []);
      setBatchMeta({ current_page: response.data?.current_page || 1, last_page: response.data?.last_page || 1, total: response.data?.total || 0 });
    } catch { /* Batch history is supplementary to the active upload queue. */ }
  }, [batchPage, dispatch]);
  useEffect(() => { refreshBatchHistory(); }, [refreshBatchHistory]);
  const refreshRows = useCallback(() => setItems(Array.from(tasks.current.values()).map((task) => ({ ...task, file: undefined }))), []);

  const updateTask = useCallback((id, changes) => {
    const task = tasks.current.get(id);
    if (!task) return;
    Object.assign(task, changes);
    refreshRows();
  }, [refreshRows]);

  const isCancelled = useCallback((task) => task.cancelled, []);
  const waitIfPaused = useCallback(async (task) => {
    while (task.paused && !task.cancelled) await new Promise((resolve) => window.setTimeout(resolve, 120));
    if (task.cancelled) throw new Error('Upload cancelled.');
  }, []);

  const uploadTask = useCallback(async (task) => {
    const key = `noor_media_upload:${task.batchItemId || 'legacy'}:${task.file.name}:${task.file.size}:${task.file.lastModified}`;
    let sessionId = task.uploadSessionId || window.localStorage.getItem(key);
    const begin = (id) => dispatch(beginMediaUpload({
      file_name: task.file.name, size_bytes: task.file.size, display_name: task.displayName,
      category: task.category, batch_item_id: task.batchItemId,
      ...(task.replacesAssetId ? { replaces_asset_id: task.replacesAssetId } : {}), ...(id ? { session_id: id } : {}),
    })).unwrap();
    let session;
    if (sessionId) {
      try {
        session = await begin(sessionId);
      } catch {
        if (task.batchItemId && task.uploadSessionId) {
          throw new Error('The saved upload session can no longer be resumed. Keep this batch for reference and register the file in a new batch.');
        }
        await dispatch(cancelMediaUpload(sessionId)).unwrap().catch(() => {});
        window.localStorage.removeItem(key);
        sessionId = null;
      }
    }
    if (!session) {
      session = await begin(null);
      sessionId = session.data.id;
      window.localStorage.setItem(key, sessionId);
    }

    if (session.data.provider === 'bunny') {
      task.provider = 'bunny';
      task.sessionId = session.data.id;
      task.totalBytes = task.file.size;
      task.uploadedBytes = 0;
      task.startedAt = Date.now();
      updateTask(task.id, { status: 'uploading', progress: 0, uploadedBytes: 0 });

      const runTus = async (uploadSession, renewed = false) => new Promise((resolve, reject) => {
        const upload = new tus.Upload(task.file, {
          endpoint: uploadSession.data.tus.endpoint,
          headers: uploadSession.data.tus.headers,
          metadata: uploadSession.data.tus.metadata,
          chunkSize: 8 * 1024 * 1024,
          retryDelays: [0, 1000, 3000, 5000, 10000],
          removeFingerprintOnSuccess: true,
          onProgress: (sent, total) => {
            task.uploadedBytes = sent;
            const elapsed = Math.max((Date.now() - task.startedAt) / 1000, 0.1);
            const speed = sent / elapsed;
            updateTask(task.id, {
              status: task.paused ? 'paused' : 'uploading', uploadedBytes: sent,
              progress: total ? Math.round(sent * 100 / total) : 0,
              speedBytesPerSecond: speed, etaSeconds: speed ? Math.ceil((total - sent) / speed) : null,
            });
          },
          onError: async (error) => {
            if (!renewed && (error.originalResponse?.getStatus?.() === 401 || error.originalResponse?.getStatus?.() === 403)) {
              try {
                const refreshed = await begin(uploadSession.data.id);
                resolve(await runTus(refreshed, true));
              } catch (renewError) { reject(renewError); }
              return;
            }
            reject(error);
          },
          onSuccess: () => resolve(),
        });
        task.tusUpload = upload;
        upload.findPreviousUploads().then((previous) => {
          if (previous.length) upload.resumeFromPreviousUpload(previous[0]);
          if (!task.paused && !task.cancelled) upload.start();
        }).catch(reject);
      });

      await runTus(session);
      if (task.cancelled) throw new Error('Upload cancelled.');
      updateTask(task.id, { status: 'processing_queue', progress: 100 });
      const completion = await dispatch(completeMediaUpload(task.sessionId)).unwrap();
      const result = completion.data || {};
      window.localStorage.removeItem(key);
      updateTask(task.id, { status: 'complete', message: task.replacesAssetId ? 'Replacement uploaded; Bunny is processing the new version.' : 'Upload completed; Bunny is processing the video.' });
      refreshBatchHistory();
      onCompleted?.(result);
      return;
    }

    let chunkSize = session.data.chunk_size;
    task.provider = 'local';
    let chunkCount = session.data.chunk_count;
    let received = new Set(session.data.received_chunks || []);
    const savedChecksums = session.data.chunk_checksums || {};
    let needsRestart = false;
    for (const index of received) {
      const start = index * chunkSize;
      const checksum = await hashChunk(task.file.slice(start, Math.min(start + chunkSize, task.file.size)));
      if (savedChecksums[String(index)] && savedChecksums[String(index)] !== checksum) {
        needsRestart = true;
        break;
      }
    }
    if (needsRestart) {
      await dispatch(cancelMediaUpload(sessionId)).unwrap().catch(() => {});
      window.localStorage.removeItem(key);
      session = await begin(null);
      sessionId = session.data.id;
      window.localStorage.setItem(key, sessionId);
      chunkSize = session.data.chunk_size;
      chunkCount = session.data.chunk_count;
      received = new Set();
    }
    task.sessionId = sessionId;
    task.totalBytes = task.file.size;
    task.uploadedBytes = Array.from(received).reduce((sum, index) => sum + Math.min(chunkSize, task.file.size - index * chunkSize), 0);
    task.startedAt = Date.now();
    updateTask(task.id, { status: task.paused ? 'paused' : 'uploading', uploadedBytes: task.uploadedBytes, progress: Math.round(task.uploadedBytes * 100 / task.totalBytes) });

    for (let index = 0; index < chunkCount; index += 1) {
      await waitIfPaused(task);
      const start = index * chunkSize;
      const chunk = task.file.slice(start, Math.min(start + chunkSize, task.file.size));
      if (!received.has(index)) {
        const chunkHash = await hashChunk(chunk);
        const body = new FormData();
        body.append('chunk', chunk, task.file.name);
        body.append('chunk_sha256', chunkHash);
        await dispatch(uploadMediaChunk({ sessionId, index, body })).unwrap();
        task.uploadedBytes += chunk.size;
      }
      const elapsedSeconds = Math.max((Date.now() - task.startedAt) / 1000, 0.1);
      const speed = task.uploadedBytes / elapsedSeconds;
      const remaining = Math.max(task.totalBytes - task.uploadedBytes, 0);
      updateTask(task.id, {
        uploadedBytes: task.uploadedBytes, progress: Math.round(task.uploadedBytes * 100 / task.totalBytes),
        speedBytesPerSecond: speed, etaSeconds: speed ? Math.ceil(remaining / speed) : null,
      });
    }

    await waitIfPaused(task);
    updateTask(task.id, { status: 'processing_queue', progress: 100 });
    let completion;
    try {
      completion = await dispatch(completeMediaUpload(sessionId)).unwrap();
    } catch (error) {
      const duplicate = error.response?.data?.data;
      if (error.response?.status === 409 && duplicate?.duplicate) {
        window.localStorage.removeItem(key);
        updateTask(task.id, { status: 'duplicate', message: `Exact duplicate of asset ${duplicate.existing_asset_id}.` });
        refreshBatchHistory();
        return;
      }
      throw error;
    }
    const result = completion.data || {};
    window.localStorage.removeItem(key);
    if (result.duplicate) {
      updateTask(task.id, { status: 'duplicate', message: `Exact duplicate of asset ${result.existing_asset_id}.` });
      refreshBatchHistory();
      return;
    }
    if (result.processing_queue === 'unavailable') {
      updateTask(task.id, {
        status: 'queue_unavailable',
        message: 'Upload stored, but media processing is unavailable. Check that the Laravel queue service is running before retrying.',
      });
    } else {
      updateTask(task.id, { status: 'complete', message: task.replacesAssetId ? 'Replacement uploaded as a new version and processing was queued.' : 'Upload completed and processing was queued.' });
    }
    refreshBatchHistory();
    onCompleted?.(result);
  }, [onCompleted, refreshBatchHistory, updateTask, waitIfPaused]);

  const startQueue = useCallback(() => {
    while (active.current < concurrencyRef.current && queue.current.length > 0) {
      const id = queue.current.shift();
      const task = tasks.current.get(id);
      if (!task || task.cancelled || task.status !== 'queued') continue;
      active.current += 1;
      updateTask(id, { status: 'uploading', error: '' });
      uploadTask(task)
        .catch((error) => {
          if (!isCancelled(task)) {
            dispatch(failMediaUploadBatchItem({ batchId: task.batchId, itemId: task.batchItemId })).unwrap().catch(() => {});
            updateTask(id, { status: 'failed', error: errorMessage(error) });
            refreshBatchHistory();
          }
        })
        .finally(() => {
          active.current -= 1;
          startQueueRef.current?.();
        });
    }
  }, [isCancelled, refreshBatchHistory, updateTask, uploadTask]);

  useEffect(() => { startQueueRef.current = startQueue; }, [startQueue]);
  useEffect(() => { startQueue(); }, [concurrency, startQueue]);

  const reattachBatchItem = (batch, item, file) => {
    if (!file) return;
    if (file.name !== item.original_name || file.size !== Number(item.size_bytes)) {
      setNotice(`Choose the original file “${item.original_name}” (${formatBytes(Number(item.size_bytes))}) to resume this upload.`);
      return;
    }
    if (Array.from(tasks.current.values()).some((task) => task.batchItemId === item.id && !['failed', 'cancelled', 'complete', 'duplicate'].includes(task.status))) {
      setNotice(`“${item.original_name}” is already active in this upload manager.`);
      return;
    }
    const id = window.crypto.randomUUID();
    const task = {
      id, file, displayName: item.display_name, category: item.category,
      replacesAssetId: item.replaces_asset_id || null, batchId: batch.id, batchItemId: item.id,
      uploadSessionId: item.upload_session_id || null, status: 'queued', progress: 0,
      uploadedBytes: 0, totalBytes: file.size, cancelled: false, paused: false,
    };
    tasks.current.set(id, task);
    queue.current.push(id);
    setNotice(item.upload_session_id
      ? `Reattached “${item.original_name}” to batch ${batch.id.slice(0, 8)}. The existing upload session will resume.`
      : `Reattached “${item.original_name}” to batch ${batch.id.slice(0, 8)}. A new session will be linked to this manifest item.`);
    refreshRows();
    startQueue();
  };

  const addFiles = async (fileList) => {
    if (replacementAsset && !['ready', 'failed'].includes(replacementAsset.status)) {
      setNotice('Wait for the latest source version to finish processing before uploading another replacement.');
      return;
    }
    if (replacementAsset && Array.from(tasks.current.values()).some((task) => task.replacesAssetId === replacementAsset.id && !['complete', 'duplicate', 'queue_unavailable', 'cancelled'].includes(task.status))) {
      setNotice('A replacement upload is already active for this source version.');
      return;
    }
    const selectedFiles = Array.from(fileList || []);
    const files = replacementAsset ? selectedFiles.slice(0, 1) : selectedFiles;
    if (replacementAsset && selectedFiles.length > 1) setNotice('Only one replacement source can be queued for this asset at a time.');
    const pending = [];
    for (const file of files) {
      const displayName = replacementAsset?.display_name || file.name.replace(/\.[^.]+$/, '').trim();
      if (Array.from(tasks.current.values()).some((task) => task.file.name === file.name && task.file.size === file.size && !['failed', 'cancelled'].includes(task.status))) continue;
      pending.push({ file, displayName, category: replacementAsset?.category || category, replaces_asset_id: replacementAsset?.id || null });
    }
    if (pending.length) {
      try {
        const created = await dispatch(createMediaUploadBatch(pending.map(({ file, displayName, ...item }) => ({
          file_name: file.name,
          display_name: displayName,
          size_bytes: file.size,
          ...item,
        })))).unwrap();
        const manifestItems = created.data?.items || [];
        if (manifestItems.length !== pending.length) throw new Error('The server did not return all registered batch items.');
        pending.forEach(({ file, displayName, category: itemCategory, replaces_asset_id }, index) => {
          const manifestItem = manifestItems[index];
          const id = window.crypto.randomUUID();
          const task = { id, file, displayName, category: itemCategory, replacesAssetId: replaces_asset_id, batchId: created.data.id, batchItemId: manifestItem.id, status: 'queued', progress: 0, uploadedBytes: 0, totalBytes: file.size, cancelled: false, paused: false };
          tasks.current.set(id, task);
          queue.current.push(id);
        });
        setNotice(`${pending.length} file${pending.length === 1 ? '' : 's'} registered in batch ${created.data.id.slice(0, 8)} and added to the upload queue.`);
        refreshBatchHistory();
      } catch (error) {
        setNotice(`Could not register this upload batch: ${errorMessage(error)}`);
        return;
      }
      refreshRows();
      startQueue();
    }
  };

  const pauseTask = (id) => {
    const task = tasks.current.get(id);
    if (!task || !['uploading', 'queued'].includes(task.status)) return;
    task.paused = true;
    if (task.tusUpload) task.tusUpload.abort(false);
    updateTask(id, { status: 'paused' });
  };

  const resumeTask = (id) => {
    const task = tasks.current.get(id);
    if (!task || task.cancelled) return;
    task.paused = false;
    if (task.tusUpload && task.sessionId && task.status === 'paused') {
      task.tusUpload.start();
      updateTask(id, { status: 'uploading' });
      return;
    }
    if (task.status === 'failed') {
      updateTask(id, { status: 'queued' });
      queue.current.push(id);
      startQueue();
    } else if (task.sessionId) updateTask(id, { status: 'uploading' });
    else {
      updateTask(id, { status: 'queued' });
      queue.current.push(id);
      startQueue();
    }
  };

  const cancelTask = async (id) => {
    const task = tasks.current.get(id);
    if (!task) return;
    task.cancelled = true;
    task.paused = false;
    if (task.tusUpload) await task.tusUpload.abort(true).catch(() => {});
    let cancellationError = null;
    if (task.sessionId) {
      try { await dispatch(cancelMediaUpload(task.sessionId)).unwrap(); } catch (error) { cancellationError = errorMessage(error); }
    } else if (task.batchId && task.batchItemId) {
      try { await dispatch(cancelMediaUploadBatchItem({ batchId: task.batchId, itemId: task.batchItemId })).unwrap(); } catch (error) { cancellationError = errorMessage(error); }
    }
    const message = cancellationError
      ? `The transfer stopped, but provider cleanup failed: ${cancellationError}`
      : task.provider === 'bunny' ? 'Upload cancelled and the linked Bunny video was deleted.' : 'Upload cancelled; temporary chunks were removed.';
    updateTask(id, { status: 'cancelled', error: '', message });
    refreshBatchHistory();
  };

  useEffect(() => () => {
    for (const task of tasks.current.values()) {
      task.paused = true;
      task.cancelled = true;
      task.tusUpload?.abort(false).catch(() => {});
    }
  }, []);

  return (
    <Stack spacing={2.5}>
      {notice && <Alert severity="info" onClose={() => setNotice('')}>{notice}</Alert>}
      <Card><CardContent>
        <Stack spacing={2}>
          {batchHistory.length > 0 && <Box>
            <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mb: 1 }}>
              <Typography variant="subtitle2">Recent upload batches</Typography>
              <Button size="small" onClick={refreshBatchHistory}>Refresh</Button>
            </Stack>
            <Stack spacing={0.75}>
              {batchHistory.map((batch) => <Accordion key={batch.id} disableGutters variant="outlined" sx={{ '&:before': { display: 'none' } }}>
                <AccordionSummary expandIcon={<Iconify icon="eva:arrow-ios-downward-fill" />}>
                  <Stack direction="row" spacing={1} justifyContent="space-between" alignItems="center" sx={{ width: '100%', pr: 1 }}>
                    <Typography variant="body2">{batch.items?.length || batch.item_count} file{(batch.items?.length || batch.item_count) === 1 ? '' : 's'} · {batch.id.slice(0, 8)}</Typography>
                    <Typography variant="caption" sx={{ textTransform: 'capitalize' }}>{batch.status}</Typography>
                  </Stack>
                </AccordionSummary>
                <AccordionDetails>
                  <Stack spacing={0.5}>
                  {batch.items?.map((item) => <Stack key={item.id} direction="row" spacing={1} alignItems="center" justifyContent="space-between">
                    <Typography variant="caption" color="text.secondary" sx={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{item.original_name} · {item.status}</Typography>
                    {['queued', 'uploading', 'failed'].includes(item.status) && <Button component="label" size="small" sx={{ flexShrink: 0 }}>
                      Attach file
                      <input hidden type="file" onChange={(event) => { const [file] = Array.from(event.target.files || []); event.target.value = ''; reattachBatchItem(batch, item, file); }} />
                    </Button>}
                  </Stack>)}
                  </Stack>
                </AccordionDetails>
              </Accordion>)}
            </Stack>
            {batchMeta.last_page > 1 && <Stack direction="row" justifyContent="space-between" alignItems="center" sx={{ mt: 1 }}>
              <Typography variant="caption" color="text.secondary">{batchMeta.total} batches · page {batchMeta.current_page} of {batchMeta.last_page}</Typography>
              <Stack direction="row" spacing={1}>
                <Button size="small" disabled={batchMeta.current_page <= 1} onClick={() => setBatchPage((page) => Math.max(1, page - 1))}>Newer</Button>
                <Button size="small" disabled={batchMeta.current_page >= batchMeta.last_page} onClick={() => setBatchPage((page) => page + 1)}>Older</Button>
              </Stack>
            </Stack>}
          </Box>}
          <Box>
            <Typography variant="h6">Upload manager</Typography>
            <Typography variant="body2" color="text.secondary">Resumable uploads. The local pipeline verifies chunk checksums; Bunny Stream uploads directly with TUS.{replacementAsset ? ` This upload creates a replacement version for ${replacementAsset.display_name || replacementAsset.original_name}.` : ''}</Typography>
          </Box>
          <Form methods={uploadOptionsMethods}>
            <Stack direction={{ xs: 'column', md: 'row' }} spacing={1.5}>
              {!replacementAsset && <Field.Select name="category" label="Asset category" size="small" fullWidth={false} sx={{ minWidth: 220 }}>
                {CATEGORIES.map(([value, label]) => <MenuItem key={value} value={value}>{label}</MenuItem>)}
              </Field.Select>}
              <Field.Select name="concurrency" label="Concurrent uploads" size="small" fullWidth={false} onChange={(event) => uploadOptionsMethods.setValue('concurrency', Number(event.target.value))} sx={{ minWidth: 190 }}>
                {[1, 2, 3].map((value) => <MenuItem key={value} value={value}>{value} at a time</MenuItem>)}
              </Field.Select>
              <Button variant="contained" onClick={() => setFileDialogOpen(true)} disabled={Boolean(replacementAsset && !['ready', 'failed'].includes(replacementAsset.status))}>{replacementAsset ? 'Select replacement source' : 'Add video files'}</Button>
            </Stack>
          </Form>
          <Box
            onDragOver={(event) => { event.preventDefault(); setDragOver(true); }}
            onDragLeave={() => setDragOver(false)}
            onDrop={(event) => { event.preventDefault(); setDragOver(false); addFiles(event.dataTransfer.files); }}
            sx={{ p: 3, textAlign: 'center', border: 1, borderStyle: 'dashed', borderColor: dragOver ? 'primary.main' : 'divider', borderRadius: 2, bgcolor: dragOver ? 'action.hover' : 'background.neutral', opacity: replacementAsset && !['ready', 'failed'].includes(replacementAsset.status) ? 0.55 : 1 }}
          >
            <Typography variant="body2">{replacementAsset ? 'Drop one replacement source file here.' : 'Drop one or more video files here to add them to the queue.'}</Typography>
          </Box>
        </Stack>
      </CardContent></Card>

      <AddFilesDialog
        open={fileDialogOpen}
        onClose={() => setFileDialogOpen(false)}
        onUpload={(files) => addFiles(files)}
        accept={{ 'video/*': [], 'video/x-matroska': ['.mkv'], 'video/quicktime': ['.mov'] }}
        multiple={!replacementAsset}
        maxFiles={replacementAsset ? 1 : 20}
        title={replacementAsset ? 'Add replacement video' : 'Add video files'}
        description="Video uploads can resume after network interruptions."
        disabled={Boolean(replacementAsset && !['ready', 'failed'].includes(replacementAsset.status))}
      />

      {items.length > 0 && (() => {
        const totalBytes = items.reduce((sum, item) => sum + (item.totalBytes || 0), 0);
        const uploadedBytes = items.reduce((sum, item) => sum + (item.uploadedBytes || 0), 0);
        return <Card><CardContent><Stack spacing={1}>
          <Stack direction="row" justifyContent="space-between"><Typography variant="subtitle2">Overall upload progress</Typography><Typography variant="body2">{formatBytes(uploadedBytes)} / {formatBytes(totalBytes)}</Typography></Stack>
          <LinearProgress variant="determinate" value={totalBytes ? uploadedBytes * 100 / totalBytes : 0} />
        </Stack></CardContent></Card>;
      })()}

      {items.map((item) => (
        <Card key={item.id}><CardContent>
          <Stack spacing={1.25}>
            <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1}>
              <Box sx={{ minWidth: 0 }}>
                <Typography variant="subtitle2" noWrap>{item.displayName}</Typography>
                <Typography variant="caption" color="text.secondary">{item.file?.name || 'Selected media'} · {formatBytes(item.uploadedBytes || 0)} / {formatBytes(item.totalBytes || 0)}</Typography>
              </Box>
              <Stack direction="row" alignItems="center" spacing={0.5}>
                <StatusChip status={item.status} />
                {['queued', 'uploading'].includes(item.status) && <ActionButton action="pause" onClick={() => pauseTask(item.id)}>Pause</ActionButton>}
                {item.status === 'paused' && <ActionButton action="activate" onClick={() => resumeTask(item.id)}>Resume</ActionButton>}
                {!['complete', 'duplicate', 'queue_unavailable', 'cancelled', 'processing_queue'].includes(item.status) && <ActionButton action="cancel" onClick={() => cancelTask(item.id)}>Cancel</ActionButton>}
                {item.status === 'failed' && <ActionButton action="retry" onClick={() => resumeTask(item.id)}>Retry</ActionButton>}
              </Stack>
            </Stack>
            <LinearProgress variant="determinate" value={item.progress || 0} />
            <Stack direction="row" justifyContent="space-between" flexWrap="wrap" gap={0.5}>
              {item.message && <Typography variant="caption" color={item.status === 'queue_unavailable' ? 'warning.main' : 'text.secondary'}>{item.message}</Typography>}
              {item.error && <Typography variant="caption" color="error.main">{item.error}</Typography>}
              {item.status === 'uploading' && item.speedBytesPerSecond > 0 && <Typography variant="caption" color="text.secondary">{formatBytes(item.speedBytesPerSecond)}/s · about {Math.ceil((item.etaSeconds || 0) / 60)} min left</Typography>}
            </Stack>
          </Stack>
        </CardContent></Card>
      ))}
      {!items.length && <Typography color="text.secondary" align="center" sx={{ py: 4 }}>No upload tasks yet.</Typography>}
    </Stack>
  );
}
