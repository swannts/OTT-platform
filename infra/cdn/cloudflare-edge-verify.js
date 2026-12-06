/**
 * Cloudflare Worker Edge Verification Contract for OTT Protected Media Origins.
 *
 * Matches App\Services\Media\CdnMediaUrlService::signCloudflare():
 *   payload = `${pathname}|${expires}|${sessionId}|${kid}`
 *   token   = base64url(HMAC-SHA256(secret, payload))
 *
 * Required Worker Bindings:
 * - CDN_KEY_RING: JSON array of `{ kid, secret, status, not_before?, not_after? }`
 * - MEDIA_ORIGIN_BUCKET (R2 binding) or PRIVATE_ORIGIN_URL + ORIGIN_AUTH_HEADER
 * - REVOKED_SESSIONS (required KV namespace; key = `revoked:${sessionId}`)
 */
export default {
  async fetch(request, env) {
    const url = new URL(request.url);
    const token = url.searchParams.get('token') || '';
    const expires = Number(url.searchParams.get('expires') || '0');
    const sessionId = url.searchParams.get('sessionId') || '';
    const kid = url.searchParams.get('kid') || 'primary';

    if (!token || !expires || !sessionId || Math.floor(Date.now() / 1000) > expires) {
      return new Response('Unauthorized or expired media token.', { status: 403 });
    }

    if (!env.REVOKED_SESSIONS) {
      return new Response('Revocation store is unavailable.', { status: 503 });
    }
    let revoked;
    try { revoked = await env.REVOKED_SESSIONS.get(`revoked:${sessionId}`); }
    catch { return new Response('Revocation lookup failed.', { status: 503 }); }
    if (revoked !== null) {
      return new Response('Playback session revoked.', { status: 403 });
    }

    let keys;
    try { keys = JSON.parse(env.CDN_KEY_RING || '[]'); } catch { keys = []; }
    if (!Array.isArray(keys)) keys = [];
    const now = Math.floor(Date.now() / 1000);
    const keyEntry = keys.find((entry) => {
      if (!entry || typeof entry.kid !== 'string' || entry.kid !== kid || typeof entry.secret !== 'string' || !entry.secret) return false;
      if (String(entry.status ?? 'active').trim().toLowerCase() !== 'active') return false;
      const before = parseKeyTime(entry.not_before);
      const after = parseKeyTime(entry.not_after);
      if (entry.not_before != null && before == null) return false;
      if (entry.not_after != null && after == null) return false;
      if (before != null && now < before) return false;
      if (after != null && now >= after) return false;
      return true;
    });

    if (!keyEntry) {
      return new Response('Signing key unavailable or retired.', { status: 403 });
    }

    const payload = `${url.pathname}|${expires}|${sessionId}|${kid}`;
    const cryptoKey = await crypto.subtle.importKey(
      'raw',
      new TextEncoder().encode(keyEntry.secret),
      { name: 'HMAC', hash: 'SHA-256' },
      false,
      ['sign']
    );
    const sigBuffer = await crypto.subtle.sign('HMAC', cryptoKey, new TextEncoder().encode(payload));
    const expectedB64Url = btoa(String.fromCharCode(...new Uint8Array(sigBuffer)))
      .replace(/\+/g, '-')
      .replace(/\//g, '_')
      .replace(/=+$/, '');

    if (!timingSafeEqual(expectedB64Url, token)) {
      return new Response('Invalid media signature.', { status: 403 });
    }

    if (env.MEDIA_ORIGIN_BUCKET) {
      const objectKey = url.pathname.replace(/^\/+/, '');
      const object = await env.MEDIA_ORIGIN_BUCKET.get(objectKey);
      if (!object) return new Response('Not Found', { status: 404 });
      const headers = new Headers();
      object.writeHttpMetadata(headers);
      headers.set('Cache-Control', 'private, no-store');
      return new Response(object.body, { headers });
    }

    return new Response('Private origin is not bound.', { status: 503 });
  },
};

function timingSafeEqual(a, b) {
  if (a.length !== b.length) return false;
  let mismatch = 0;
  for (let i = 0; i < a.length; i++) {
    mismatch |= a.charCodeAt(i) ^ b.charCodeAt(i);
  }
  return mismatch === 0;
}

function parseKeyTime(value) {
  if (value == null || value === '') return null;
  if (typeof value === 'number' && Number.isFinite(value)) return Math.floor(value);
  if (typeof value === 'string' && /^\d+$/.test(value.trim())) return Number(value.trim());
  if (typeof value !== 'string' || !/(Z|[+-]\d\d:\d\d)$/.test(value)) return null;
  const parsed = Date.parse(value);
  return Number.isFinite(parsed) ? Math.floor(parsed / 1000) : null;
}
