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
