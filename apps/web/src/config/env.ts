export function getBrandName(): string {
  return (process.env.NEXT_PUBLIC_APP_NAME ?? '').trim();
}

export function getSiteUrl(): string {
  return (process.env.NEXT_PUBLIC_SITE_URL ?? '').trim().replace(/\/+$/, '');
}

export function getApiUrl(): string {
  return (process.env.NEXT_PUBLIC_API_URL ?? '').trim().replace(/\/+$/, '');
}

export function getServerApiUrl(): string {
  const internalUrl = (process.env.INTERNAL_API_URL ?? '').trim();
  const publicUrl = getApiUrl();
  return (internalUrl || publicUrl).replace(/\/+$/, '');
}
