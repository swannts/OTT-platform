import type { DrmConfig } from '@/types';

export function licenseSystems(config: DrmConfig) {
  if (!config.enabled || !config.license_url || !config.entitlement_token) return null;
  const licenseUrl = '/api/backend/v3/playback/drm-license';
  switch (config.provider?.toLowerCase()) {
    case 'widevine':
      return { 'com.widevine.alpha': { licenseUrl } };
    case 'playready':
      return { 'com.microsoft.playready': { licenseUrl } };
    case 'fairplay': {
      if (!config.certificate_url || !URL.canParse(config.certificate_url)) return null;
      const cert = new URL(config.certificate_url);
      if (cert.protocol !== 'https:' || cert.username || cert.password || cert.hash) return null;
      return { 'com.apple.fps': { licenseUrl, serverCertificateUrl: cert.href } };
    }
    default:
      return null;
  }
}

export function dashProtection(config: DrmConfig) {
  const settings = licenseSystems(config);
  if (!settings || !config.entitlement_token || 'com.apple.fps' in settings) return null;
  const system = 'com.microsoft.playready' in settings ? 'com.microsoft.playready' : 'com.widevine.alpha';
  const licenseUrl = settings[system]?.licenseUrl;
  if (!licenseUrl) return null;
  return {
    [system]: {
      serverURL: licenseUrl,
      httpRequestHeaders: { 'X-DRM-Entitlement-Token': config.entitlement_token },
    },
  };
}
