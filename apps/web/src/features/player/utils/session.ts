export function manifestFormat(type: string, url: string) {
  return /^(dash|application\/dash\+xml)$/i.test(type) || /\.mpd(?:[?#]|$)/i.test(url)
    ? 'dash' : 'hls';
}

export function retryDelay(status: number | undefined, failures: number) {
  if (status && status < 500 && ![408, 429].includes(status)) return null;
  return [2000, 5000, 10000][failures] ?? null;
}

export function watchClock() {
  let since: number | undefined;
  let pending = 0;
  function update(active: boolean, now = performance.now()) {
    if (since !== undefined) pending += Math.max(0, now - since);
    since = active ? now : undefined;
  }
  return {
    update,
    take(now = performance.now()) {
      update(since !== undefined, now);
      const seconds = Math.floor(pending / 1000);
      pending -= seconds * 1000;
      return seconds;
    },
  };
}

// Same-origin players can share a server session. Only the last owner ends it.
// Without Web Locks, allow the backend lease to expire rather than evict a peer.
export function holdSession(id: string, end: () => Promise<void>) {
  const locks = navigator.locks;
  if (!locks) return () => {};
  const name = 'ott-playback-' + id;
  let release!: () => void;
  const held = new Promise<void>(resolve => { release = resolve; });
  const owner = locks.request(name, { mode: 'shared' }, () => held);
  return () => {
    release();
    void owner.then(() => locks.request(name, { ifAvailable: true }, async lock => {
      if (lock) await end();
    })).catch(() => undefined);
  };
}
