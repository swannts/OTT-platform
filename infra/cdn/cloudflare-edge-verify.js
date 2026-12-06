/**
 * Cloudflare Worker Edge Verification Contract for OTT Protected Media Origins.
 *
 * Matches App\Services\Media\CdnMediaUrlService::signCloudflare():
 *   payload = `${pathname}|${expires}|${sessionId}|${kid}`
 *   token   = hex(HMAC-SHA256(secret, payload))
 *
 * Required Worker Bindings:
 * - CDN_KEY_RING: JSON array of `{ kid, secret, not_before?, not_after? }`
 * - MEDIA_ORIGIN_BUCKET (R2 binding) or PRIVATE_ORIGIN_URL + ORIGIN_AUTH_HEADER
 * - REVOKED_SESSIONS (optional KV namespace; key = `revoked:${sessionId}`)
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

    if (env.REVOKED_SESSIONS) {
      const revoked = await env.REVOKED_SESSIONS.get(`revoked:${sessionId}`);
      if (revoked !== null) {
        return new Response('Playback session revoked.', { status: 403 });
      }
    }

    const keys = JSON.parse(env.CDN_KEY_RING || '[]');
    const nowIso = new Date().toISOString();
    const keyEntry = keys.find((entry) => {
      if (entry.kid !== kid || !entry.secret) return false;
      if (entry.not_before && nowIso < entry.not_before) return false;
      if (entry.not_after && nowIso > entry.not_after) return false;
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
