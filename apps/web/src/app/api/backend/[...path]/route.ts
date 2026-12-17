import type { NextRequest } from 'next/server';
import { NextResponse } from 'next/server';

const SESSION_COOKIE = 'noor_session';
// Browser maximum practical persistent cookie lifetime (~400 days), renewed on activity.
const TOKEN_COOKIE_TTL = 60 * 60 * 24 * 400;

type JsonRecord = Record<string, unknown>;

function findToken(value: unknown, depth = 0): string | null {
  if (!value || typeof value !== 'object' || depth > 5) return null;
  const record = value as JsonRecord;
  for (const key of ['api_token', 'token']) {
    if (typeof record[key] === 'string' && record[key]) return record[key] as string;
  }
  for (const nested of Object.values(record)) {
    const token = findToken(nested, depth + 1);
    if (token) return token;
  }
  return null;
}

function stripTokens(value: unknown): unknown {
  if (Array.isArray(value)) return value.map(stripTokens);
  if (!value || typeof value !== 'object') return value;
  return Object.fromEntries(
    Object.entries(value as JsonRecord)
      .filter(([key]) => key !== 'api_token' && key !== 'token')
      .map(([key, nested]) => [key, stripTokens(nested)]),
  );
}

function setSessionCookie(response: NextResponse, token: string, secure: boolean): void {
  response.cookies.set(SESSION_COOKIE, token, {
    httpOnly: true,
    secure,
    sameSite: 'lax',
    path: '/',
    maxAge: TOKEN_COOKIE_TTL,
  });
}

function clearSession(response: NextResponse, secure: boolean): void {
  response.cookies.set(SESSION_COOKIE, '', {
    httpOnly: true,
    secure,
    sameSite: 'lax',
    path: '/',
    maxAge: 0,
  });
}

function isPublicVisitorAnalyticsPath(path: string[]): boolean {
  return path.length === 3 && path[0] === 'v3' && path[1] === 'analytics' && path[2] === 'events';
}

function addVisitorAnalyticsCorsHeaders(headers: Headers): Headers {
  headers.set('access-control-allow-origin', '*');
  headers.set('access-control-allow-methods', 'POST, OPTIONS');
  headers.set('access-control-allow-headers', 'Accept, Authorization, Content-Type, Accept-Language, App-Locale');
  headers.set('access-control-max-age', '600');
  return headers;
}

async function forward(request: NextRequest, context: { params: Promise<{ path: string[] }> }): Promise<NextResponse> {
  const { path } = await context.params;
  if (path.length === 0 || path.some((segment) => !/^[A-Za-z0-9._~-]+$/.test(segment) || segment === '.' || segment === '..')) {
    return NextResponse.json({ message: 'Invalid API path.' }, { status: 400 });
  }
  const isLicense = path.join('/') === 'v3/playback/drm-license';
  const apiBase = isLicense ? process.env.DRM_LICENSE_API_BASE?.trim() : process.env.INTERNAL_API_URL?.trim() || process.env.NEXT_PUBLIC_API_URL?.trim()
    || (process.env.NODE_ENV === 'production' ? '' : 'http://localhost:8000/api');
  if (!apiBase) return NextResponse.json({ message: 'Customer API unavailable.' }, { status: 503 });
  const normalizedBase = apiBase.replace(/\/$/, '');
  const encodedPath = path.map((segment) => encodeURIComponent(segment)).join('/');
  const target = new URL(`${normalizedBase}/${encodedPath}${request.nextUrl.search}`);
  const isPublicVisitorAnalytics = isPublicVisitorAnalyticsPath(path);
  const origin = request.headers.get('origin');
  const forwardedHost = request.headers.get('x-forwarded-host') || request.headers.get('host');
  const allowedOrigins = new Set<string>([request.nextUrl.origin]);
  if (forwardedHost) {
    const proto = request.headers.get('x-forwarded-proto') || request.nextUrl.protocol.replace(':', '');
    allowedOrigins.add(`${proto}://${forwardedHost}`);
  }
  if (!isPublicVisitorAnalytics && origin && !allowedOrigins.has(origin)) {
    return NextResponse.json({ message: 'Origin is not allowed.' }, { status: 403 });
  }
  const fetchSite = request.headers.get('sec-fetch-site');
  if (!isPublicVisitorAnalytics && fetchSite && fetchSite !== 'same-origin') {
    return NextResponse.json({ message: 'Cross-site requests are not allowed.' }, { status: 403 });
  }

  const cookieToken = request.cookies.get(SESSION_COOKIE)?.value;
  const headers = new Headers({
    Accept: request.headers.get('accept') || 'application/json',
    'app-locale': request.headers.get('app-locale') || 'bn',
    'Accept-Language': request.headers.get('accept-language') || 'bn',
  });
  const contentType = request.headers.get('content-type');
  if (contentType) headers.set('content-type', contentType);
  if (cookieToken && !isPublicVisitorAnalytics) headers.set('authorization', `Bearer ${cookieToken}`);

  if (isLicense) {
    const entitlement = request.headers.get('x-drm-entitlement-token');
    if (request.method !== 'POST' || !cookieToken || !entitlement || entitlement.length > 4096) {
      return NextResponse.json({ message: 'Invalid license request.' }, { status: 403 });
    }
    headers.set('x-drm-entitlement-token', entitlement);
    headers.set('content-type', 'application/octet-stream');
  }

  let body: ArrayBuffer | undefined;
  if (!['GET', 'HEAD'].includes(request.method)) body = await request.arrayBuffer();

  if (isLicense && (!body?.byteLength || body.byteLength > 65536)) {
    return NextResponse.json({ message: 'Invalid license challenge.' }, { status: 422 });
  }

  let upstream: Response;
  try {
    upstream = await fetch(target, {
      method: request.method,
      redirect: isLicense ? 'error' : 'follow',
      headers,
      body,
      cache: 'no-store',
      signal: AbortSignal.timeout(25_000),
    });
  } catch {
    const errorHeaders = new Headers({ 'content-type': 'application/json' });
    if (isPublicVisitorAnalytics) addVisitorAnalyticsCorsHeaders(errorHeaders);
    return NextResponse.json({ message: 'The service is temporarily unavailable.' }, { status: 502, headers: errorHeaders });
  }

  const responseHeaders = new Headers({
    'cache-control': 'private, no-store, max-age=0',
    'content-type': upstream.headers.get('content-type') || 'application/json',
  });
  if (isPublicVisitorAnalytics) addVisitorAnalyticsCorsHeaders(responseHeaders);
  const isHttps =
    request.nextUrl.protocol === 'https:' ||
    request.headers.get('x-forwarded-proto')?.split(',')[0]?.trim() === 'https';
  const routeName = path[0];
  if (routeName === 'login' || routeName === 'register' || routeName === 'social-login') {
    const raw = await upstream.text();
    let payload: unknown = raw;
    try {
      payload = JSON.parse(raw);
    } catch {
      // Preserve an unexpected non-JSON authentication response.
    }
    const token = findToken(payload);
    const response = NextResponse.json(stripTokens(payload), { status: upstream.status, headers: responseHeaders });
    if (upstream.ok && token) {
      setSessionCookie(response, token, isHttps);
    }
    return response;
  }

  const upstreamContentType = upstream.headers.get('content-type') || 'application/json';
  const isPlaybackRewriteTarget =
    !isLicense && path.includes('playback') &&
    Boolean(process.env.INTERNAL_API_URL) &&
    (upstreamContentType.includes('json') ||
      upstreamContentType.includes('mpegurl') ||
      upstreamContentType.includes('dash+xml') ||
      upstreamContentType.includes('text/plain'));

  if (isPlaybackRewriteTarget) {
    const internalBase = normalizedBase;
    const escapedInternalBase = internalBase.replaceAll('/', '\\/');
    const text = (await upstream.text())
      .replaceAll(internalBase, '/api/backend')
      .replaceAll(escapedInternalBase, '\\/api\\/backend');
    const response = new NextResponse(text, { status: upstream.status, headers: responseHeaders });
    if (upstream.status === 401 || routeName === 'logout') {
      clearSession(response, isHttps);
    } else if (upstream.ok && cookieToken && !isPublicVisitorAnalytics) {
      setSessionCookie(response, cookieToken, isHttps);
    }
    return response;
  }

  const response = new NextResponse(upstream.body, { status: upstream.status, headers: responseHeaders });

  if (upstream.status === 401 || routeName === 'logout') {
    clearSession(response, isHttps);
  } else if (upstream.ok && cookieToken && !isPublicVisitorAnalytics) {
    setSessionCookie(response, cookieToken, isHttps);
  }
  return response;
}

export const GET = forward;
export const POST = forward;
export const PUT = forward;
export const PATCH = forward;
export const DELETE = forward;

export async function OPTIONS(
  _request: NextRequest,
  context: { params: Promise<{ path: string[] }> },
): Promise<NextResponse> {
  const { path } = await context.params;
  if (!isPublicVisitorAnalyticsPath(path)) {
    return new NextResponse(null, { status: 405, headers: { allow: 'GET, POST, PUT, PATCH, DELETE' } });
  }

  return new NextResponse(null, { status: 204, headers: addVisitorAnalyticsCorsHeaders(new Headers()) });
}
