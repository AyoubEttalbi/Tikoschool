/**
 * The one WhatsApp connection this process is allowed to have.
 *
 * WHY THIS FILE EXISTS (incident of 28-29 Dec 2026)
 * -------------------------------------------------
 * The « Connecter » button was sent twice, two seconds apart. Each /connect opened a new
 * socket, and ending the old one fired its `close` event, whose handler scheduled ANOTHER
 * connect(). Two live sockets then shared one set of credentials. WhatsApp allows a single
 * connection per linked device, so it closed the older with code 440 (connectionReplaced);
 * that one reconnected 3 seconds later and evicted the other, forever: ~900 reconnects an
 * hour, 100% of a one-CPU server, the host throttling it, and the whole school locked out.
 *
 * THE RULES THAT MAKE IT IMPOSSIBLE
 *  1. One generation at a time. Every socket belongs to a generation; events from an older
 *     generation are ignored, so a socket we dropped can never schedule anything.
 *  2. One pending reconnect at a time, always cancelled before a new socket is opened.
 *  3. connect/logout requests are serialised, and a repeated connect request while a session
 *     is already being opened (or a QR is on screen) joins it instead of starting another.
 *  4. Retries back off exponentially. Only a connection that STAYED up resets the delay: in
 *     a replacement war every attempt "succeeds" for a second, so opening alone proves nothing.
 *  5. Being replaced (440) means somebody else holds the session. It is retried slowly.
 *
 * Everything external (socket factory, timers, clock) is injected so the tests can replay
 * the incident without a phone.
 */
export const CODE = {
  loggedOut: 401,
  connectionReplaced: 440,
  restartRequired: 515,
};

export const TIMING = {
  retryBaseMs: 3_000,
  retryMaxMs: 5 * 60_000,
  replacedBaseMs: 60_000,
  replacedMaxMs: 30 * 60_000,
  // How long a connection must hold before the failures behind it are forgiven.
  stableAfterMs: 2 * 60_000,
  // A session younger than this is still being opened: a second request joins it.
  joinWindowMs: 30_000,
};

export function createConnection({
  openSocket,
  clearAuth,
  onQr = () => {},
  log = console.log,
  timing = TIMING,
  now = Date.now,
  setTimer = setTimeout,
  clearTimer = clearTimeout,
  random = Math.random,
}) {
  let sock = null;
  let state = 'connecting';
  let qr = null;
  let generation = 0;
  let startedAt = null;
  let failures = 0;
  let replacements = 0;
  let lastCode = null;
  let retryTimer = null;
  let retryAt = null;
  let stableTimer = null;
  let queue = Promise.resolve();

  const cancelTimers = () => {
    clearTimer(retryTimer);
    clearTimer(stableTimer);
    retryTimer = null;
    retryAt = null;
    stableTimer = null;
  };

  /** Drop the current socket. Its generation is retired FIRST, so its events are deaf. */
  const drop = () => {
    generation += 1;
    cancelTimers();
    const old = sock;
    sock = null;
    qr = null;
    startedAt = null;
    try {
      old?.end?.(undefined);
    } catch {
      // Already gone.
    }
  };

  const scheduleRetry = (code) => {
    let delay;

    if (code === CODE.restartRequired && failures === 0) {
      // Normal, once, straight after pairing: WhatsApp asks for a fresh connection.
      failures += 1;
      delay = timing.retryBaseMs;
    } else if (code === CODE.connectionReplaced) {
      delay = Math.min(timing.replacedBaseMs * 2 ** replacements, timing.replacedMaxMs);
      replacements += 1;
    } else {
      delay = Math.min(timing.retryBaseMs * 2 ** failures, timing.retryMaxMs);
      failures += 1;
      // Jitter, so a WhatsApp outage does not end with every gateway retrying in step.
      delay = Math.round(delay * (1 + random() * 0.2));
    }

    clearTimer(retryTimer);
    retryAt = now() + delay;
    retryTimer = setTimer(() => {
      retryTimer = null;
      retryAt = null;
      serialise(open);
    }, delay);

    return delay;
  };

  /** Open a socket, replacing whatever was there. Only ever called through serialise(). */
  const open = async () => {
    drop();
    const mine = generation;
    const isCurrent = () => mine === generation;
    state = 'connecting';
    startedAt = now();

    let next;
    try {
      next = await openSocket({
        isCurrent,
        onUpdate: (u) => {
          if (isCurrent()) handleUpdate(u);
        },
      });
    } catch (e) {
      if (!isCurrent()) return;
      const delay = scheduleRetry(null);
      log(`[wa] could not open a connection: ${e?.message} (retry in ${Math.round(delay / 1000)}s)`);
      return;
    }

    if (!isCurrent()) {
      // The connection died, or was dropped, while the factory was still returning it.
      try {
        next?.end?.(undefined);
      } catch {
        // Already gone.
      }
      return;
    }

    sock = next;
  };

  const handleUpdate = (u) => {
    if (u.qr) {
      qr = u.qr;
      state = 'qr';
      onQr(u.qr);
    }

    if (u.connection === 'open') {
      state = 'open';
      qr = null;
      log('[wa] connected');
      clearTimer(stableTimer);
      stableTimer = setTimer(() => {
        failures = 0;
        replacements = 0;
        lastCode = null;
      }, timing.stableAfterMs);
    }

    if (u.connection === 'close') {
      const code = u.lastDisconnect?.error?.output?.statusCode ?? null;
      lastCode = code;
      // Retire the dead socket before anything else, so it cannot report twice.
      drop();

      if (code === CODE.loggedOut) {
        state = 'logged_out';
        log('[wa] closed, code 401 (logged out — ask for a new QR code from the app)');
        return;
      }

      state = 'connecting';
      const delay = scheduleRetry(code);
      log(
        `[wa] closed, code ${code} (retry in ${Math.round(delay / 1000)}s)` +
          (code === CODE.connectionReplaced ? ' — this WhatsApp session is open somewhere else' : ''),
      );
    }
  };

  /** Run one session change at a time, in order; a failure never blocks the next one. */
  const serialise = (task) => {
    const run = queue.then(task);
    queue = run.catch(() => {});
    return run;
  };

  /** True while a session is already on its way, so another request must not start one. */
  const isOpening = () =>
    state === 'qr' ||
    (state === 'connecting' && startedAt !== null && now() - startedAt < timing.joinWindowMs);

  return {
    start: () => serialise(open),

    /** The « Connecter » button. Safe to call any number of times, at any speed. */
    requestConnect: () =>
      serialise(async () => {
        if (state === 'open' || isOpening()) {
          return { state, joined: true };
        }
        // Credentials are wiped ONLY when WhatsApp already declared them dead.
        if (state === 'logged_out') clearAuth();
        failures = 0;
        replacements = 0;
        await open();
        return { state, joined: false };
      }),

    /** Unlink the phone on purpose, then offer a new QR code. */
    logout: () =>
      serialise(async () => {
        const current = sock;
        // Retire it before unlinking: the 401 this causes is expected, not news.
        generation += 1;
        try {
          await current?.logout?.();
        } catch (e) {
          log('[wa] logout returned', e?.message);
        }
        drop();
        clearAuth();
        failures = 0;
        replacements = 0;
        await open();
        return { state };
      }),

    stop: drop,
    socket: () => sock,
    status: () => ({
      state,
      qr,
      lastCode,
      failures: failures + replacements,
      retryInSeconds: retryAt === null ? null : Math.max(0, Math.round((retryAt - now()) / 1000)),
    }),
  };
}
