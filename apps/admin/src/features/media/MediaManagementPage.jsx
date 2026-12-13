'use client';

import { useMemo } from 'react';
import { useUrlTabs } from 'src/hooks/use-url-tabs';

import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Stack from '@mui/material/Stack';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
import Typography from '@mui/material/Typography';

import { DashboardContent } from 'src/layouts/dashboard';
import { useAuthContext } from 'src/auth/hooks';
import { Iconify } from 'src/components/iconify';
import { MediaLibrary } from './components/MediaLibrary';
import { MediaOverview } from './components/MediaOverview';
import { SectionAnalyticsSummary } from 'src/features/analytics/components/SectionAnalyticsSummary';
import {
  AudioSubtitleAssets,
  MediaAnalyticsPanel,
  MediaArchivePage,
  MediaArtworkPanel,
  MediaProcessingQueue,
  MediaQualityQueue,
  MediaReplacementApprovals,
  MediaStoragePage,
} from './components/MediaOperationsSections';
import { MediaUploadManager } from './components/MediaUploadManager';
import { MediaProviderSettings } from './components/MediaProviderSettings';

const TABS = [
  { id: 'overview', label: 'Overview', permission: 'media.view' },
  { id: 'library', label: 'Media library', permission: 'media.view' },
  { id: 'artwork', label: 'Artwork', permission: 'media.view' },
  { id: 'uploads', label: 'Upload videos', permission: 'media.upload' },
  { id: 'processing', label: 'Processing queue', permission: 'media.view' },
  { id: 'quality', label: 'Quality control', permission: 'media.quality.review' },
  { id: 'replacements', label: 'Replacement approvals', permission: 'media.quality.review' },
  { id: 'tracks', label: 'Audio and subtitles', permission: 'media.view' },
  { id: 'analytics', label: 'Analytics', permission: 'media.view' },
  { id: 'storage', label: 'Storage', permission: 'media.storage.view' },
  { id: 'archive', label: 'Archive', permission: 'media.view' },
  { id: 'providers', label: 'Providers', permission: 'media.view' },
];

export function MediaManagementPage() {
  const { user } = useAuthContext();
  const permissions = useMemo(() => new Set(user?.permissions || []), [user?.permissions]);
  const visibleTabs = useMemo(() => TABS.filter(({ id, permission }) => permissions.has(permission) && (id !== 'quality' || permissions.has('media.quality.review'))), [permissions]);
  const visibleTabIds = useMemo(() => visibleTabs.map(({ id }) => id), [visibleTabs]);
  const { value: activeTab, onChange: handleTabChange, setValue: setActiveTab } = useUrlTabs('/dashboard/media', visibleTabIds, visibleTabIds[0]);
  const canRetry = permissions.has('media.transcode.retry');
  const canArchive = permissions.has('media.delete');
  const canManageProcessing = permissions.has('media.processing.manage');
  const canRestore = permissions.has('media.archive.restore');
  const canShareSearches = permissions.has('media.saved_searches.share');
  const canUpload = permissions.has('media.upload');
  const canApproveReplacements = permissions.has('media.quality.review');

  const content = {
    overview: <MediaOverview />,
    library: <MediaLibrary canDelete={canArchive} canRetry={canRetry} canShareSearches={canShareSearches} />,
    artwork: <MediaArtworkPanel canUpload={canUpload} />,
    processing: <MediaProcessingQueue canManage={canManageProcessing} canRetry={canRetry} />,
    quality: <MediaQualityQueue />,
    replacements: <MediaReplacementApprovals canApprove={canApproveReplacements} />,
    tracks: <AudioSubtitleAssets />,
    analytics: <MediaAnalyticsPanel />,
    storage: <MediaStoragePage />,
    archive: <MediaArchivePage canRestore={canRestore} />,
    providers: <MediaProviderSettings />,
  };

  if (!visibleTabs.length) {
    return <DashboardContent><Alert severity="error">Your account does not have permission to view media operations.</Alert></DashboardContent>;
  }

  return (
    <DashboardContent>
      <Stack direction={{ xs: 'column', sm: 'row' }} justifyContent="space-between" alignItems={{ sm: 'center' }} spacing={1.5} sx={{ mb: 3 }}>
        <Box>
          <Typography variant="h4">Media operations</Typography>
          <Typography variant="body2" color="text.secondary" sx={{ mt: 0.75 }}>
            Manage private media assets, processing, quality review, storage, and recovery.
          </Typography>
        </Box>
        {canUpload && <Button variant="contained" startIcon={<Iconify icon="solar:upload-bold" />} onClick={() => setActiveTab('uploads')}>
          Upload video
        </Button>}
      </Stack>
      <Box sx={{ mb: 3 }}><SectionAnalyticsSummary domain="media" /></Box>
      <Tabs
        value={activeTab}
        onChange={handleTabChange}
        variant="scrollable"
        allowScrollButtonsMobile
        sx={{ mb: 3, borderBottom: 1, borderColor: 'divider' }}
      >
        {visibleTabs.map(({ id, label }) => <Tab key={id} value={id} label={label} />)}
      </Tabs>
      {permissions.has('media.upload') && (
        <Box sx={{ display: activeTab === 'uploads' ? 'block' : 'none' }}>
          <MediaUploadManager />
        </Box>
      )}
      {activeTab !== 'uploads' && content[activeTab]}
    </DashboardContent>
  );
}
