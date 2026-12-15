// Run with Node 22.18+ using node --test apps/web/tests/customer-api.test.mjs
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { manifestFormat, retryDelay, watchClock, holdSession } from '../src/features/player/utils/session.ts';

test('renewal preserves the media format even with a signed manifest', () => {
  assert.equal(manifestFormat('DASH', '/opaque'), 'dash');
  assert.equal(manifestFormat('URL', '/video.mpd?signature=x'), 'dash');
  assert.equal(manifestFormat('HLS', '/master.m3u8'), 'hls');
});

test('retry transient failures only and cap retries', () => {
  for (const status of [undefined, 408, 429, 503]) {
    assert.deepEqual([0, 1, 2, 3].map(i => retryDelay(status, i)), [2000, 5000, 10000, null]);
  }
  for (const status of [401, 403, 404]) assert.equal(retryDelay(status, 0), null);
});

test('count only active intervals and carry fractional seconds', () => {
  const clock = watchClock();
  clock.update(true, 0);
  clock.update(false, 2500);
  assert.equal(clock.take(15000), 2);
  clock.update(true, 29500);
  assert.equal(clock.take(30000), 1);
  assert.equal(clock.take(30000), 0);
});

test('only last tab releases shared server session', async t => {
  let owners = 0;
  let ended = 0;
  const previous = Object.getOwnPropertyDescriptor(navigator, 'locks');
  t.after(() => {
    if (previous) Object.defineProperty(navigator, 'locks', previous);
    else delete navigator.locks;
  });
  Object.defineProperty(navigator, 'locks', { configurable: true, value: {
    async request(name, options, callback) {
      if (options.ifAvailable) return callback(owners ? null : { name });
      owners++;
      try { await callback({ name }); } finally { owners--; }
    },
  } });
  const open = () => holdSession('same', async () => { ended++; });
  const a = open(), b = open();
  a();
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(ended, 0);
  b();
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(ended, 1);
});

const read = path => readFileSync(new URL('../../' + path, import.meta.url), 'utf8');
const routes = ['commerce', 'billing', 'playback'].map(name =>
  read('customer-api-rust/src/modules/' + name + '/routes.rs')).join('\n').replace(/\s/g, '');
const web = read('web/src/lib/api.ts');
const mobile = read('mobile/lib/network/core_api.dart');
const endpoints = read('mobile/lib/utils/api_end_points.dart');

test('web payment and subscription paths match Rust methods', () => {
  for (const action of ['process-payment', 'verify-payment', 'cancel', 'calculate-price']) {
    const path = '/v3/subscription/' + action;
    assert.ok(web.includes("'" + path + "', {\n      method: 'POST'"), path);
    assert.ok(routes.includes('.post("' + path + '"'), path);
  }
  assert.ok(web.includes("'/v3/user/subscription'"));
  assert.ok(routes.includes('.get("/v3/user/subscription"'));
});

test('Flutter versioned endpoints resolve to Rust routes', () => {
  assert.match(read('mobile/lib/configs.dart'), /API_VERSION = 3;/);
  for (const [key, method] of [['trialEligibility', 'get'], ['trialEnrollment', 'post'], ['playbackDetails', 'post']]) {
    const path = endpoints.split(key + " = '")[1].split("'")[0];
    const request = mobile.split('APIEndPoints.' + key)[1].split(') as Map')[0];
    assert.ok(request.includes('manageApiVersion: true'), path);
    assert.ok(request.includes('HttpMethodType.' + method.toUpperCase()), path);
    assert.ok(routes.includes('.' + method + '("/v3/' + path + '"'), path);
  }
  for (const action of ['heartbeat', 'end']) {
    assert.ok(mobile.includes('APIEndPoints.playbackSessions}/$sessionId/' + action));
    assert.ok(routes.includes('.post("/v3/playback/sessions/{session_id}/' + action + '"'));
  }
});

// Run the real client methods with a deterministic HTTP transport and browser profile.
async function customerClient(reply) {
  const { stripTypeScriptTypes } = await import('node:module');
  const { runInNewContext } = await import('node:vm');
  const source = stripTypeScriptTypes(web.slice(web.indexOf('class ApiClient'))).replace(/^export /gm, '');
  const requests = [];
  const api = runInNewContext(source + '\napi;', {
    Headers, FormData, ApiRequestError: Error,
    window: { localStorage: { getItem: () => '17' } },
    apiHttpClient: { request: async ({ url, method, data }) => {
      requests.push({ url, method, body: JSON.parse(data) });
      return { data: reply };
    } },
  });
  return { api, requests };
}

test('playback serializes Rust input types and returns subtitles and quality', async () => {
  const { api, requests } = await customerClient({ status: true, data: {
    playback_session: { session_id: 's1', media_version: 'asset:42' },
    video_qualities: [{ url_type: 'HLS', quality: 'Auto', url: 'master.m3u8' }],
    subtitles: [{ subtitle_file: 'bn.vtt' }],
  } });
  const details = await api.getPlaybackDetails(42, 'movie');
  assert.deepEqual(requests[0].body, { id: '42', type: 'movie', profile_id: 17 });
  assert.equal(details.subtitles[0].subtitle_file, 'bn.vtt');
  assert.equal(details.video_qualities[0].quality, 'Auto');
  assert.equal(details.media_version, 'asset:42');
});

test('subscription and rental verification serialize SSLCOMMERZ identifiers', async () => {
  const { api, requests } = await customerClient({ status: true, data: {
    subscription: { id: 3 }, ppv: { id: 4 },
  } });
  const params = { gateway: 'sslcommerz', tran_id: 'order-42', val_id: 'validation' };
  assert.equal((await api.verifySubscriptionPayment(params)).subscription.id, 3);
  assert.equal((await api.verifyPayPerViewPayment(params.gateway, params.tran_id, params.val_id)).ppv.id, 4);
  for (const request of requests) assert.deepEqual(request.body, params);
});

test('empty and rejected verification responses cannot mark a purchase as paid', async () => {
  for (const reply of [{status: true, data: {}}, {status: false, message: 'Refunded'}]) {
    const { api } = await customerClient(reply);
    await assert.rejects(api.verifySubscriptionPayment({ gateway: 'sslcommerz', tran_id: '42' }));
    await assert.rejects(api.verifyPayPerViewPayment('sslcommerz', '42'));
  }
});

test('every Flutter endpoint constant has a matching Rust route or dynamic prefix', async () => {
  const { readdirSync } = await import('node:fs');
  const base = new URL('../../customer-api-rust/src/modules/', import.meta.url);
  const rustPaths = readdirSync(base, { recursive: true })
    .filter(file => file.endsWith('routes.rs'))
    .flatMap(file => Array.from(readFileSync(new URL(file, base), 'utf8')
      .matchAll(/\.(?:get|post|patch|put|delete)\(\s*"\/([^"]+)"/g), m => m[1]));
  const constants = Array.from(endpoints.split('class ApiRequestKeys')[0]
    .matchAll(/static const String \w+ = '([^']+)'/g), m => m[1]);
  assert.ok(constants.length >= 88);
  for (const path of constants) {
    assert.ok(rustPaths.some(route => [path, 'v3/' + path].some(candidate =>
      route === candidate || route.startsWith(candidate + '/{'))), path);
  }
});

test('provider configuration pins the proxy, requires FairPlay certificates and refreshes DASH tokens', async () => {
  const { licenseSystems, dashProtection } = await import('../src/features/player/utils/licenseSystems.ts');
  const base = { enabled: true, license_url: 'https://example.org/api/v3/playback/drm-license', entitlement_token: 'first' };
  for (const [provider, key] of [['widevine', 'com.widevine.alpha'], ['playready', 'com.microsoft.playready']]) {
    const config = { ...base, provider };
    assert.equal(licenseSystems(config)[key].licenseUrl, '/api/backend/v3/playback/drm-license');
    const next = dashProtection({ ...config, entitlement_token: 'second' });
    assert.equal(next[key].httpRequestHeaders['X-DRM-Entitlement-Token'], 'second');
  }
  const fairplay = { ...base, provider: 'fairplay', certificate_url: 'https://media.example.org/fps.cer' };
  assert.equal(licenseSystems(fairplay)['com.apple.fps'].serverCertificateUrl, fairplay.certificate_url);
  assert.equal(licenseSystems({ ...fairplay, certificate_url: 'http://media.example.org/cert' }), null);
  assert.equal(licenseSystems({ ...base, provider: 'fairplay' }), null);
  assert.equal(dashProtection(fairplay), null);
  assert.equal(licenseSystems({ ...base, provider: 'unknown' }), null);
});

test('DASH authorization and renewal both send the format', async () => {
  const { api, requests } = await customerClient({status: true, data: {video_qualities: []}});
  await api.getPlaybackDetails('42', 'movie', 'dash');
  await api.heartbeatPlaybackSession('s1', 'dash');
  assert.deepEqual(requests.map(r => r.body.format), ['dash', 'dash']);
});
