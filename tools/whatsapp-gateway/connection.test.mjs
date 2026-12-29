import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createConnection, TIMING } from './connection.mjs';

/*
 * A WhatsApp that behaves like the real one where it matters: a linked device has ONE
 * connection, and a second one closes the first with code 440. Ending a socket reports a
 * close with no code, exactly as Baileys does.
 */
function world({ paired = true } = {}) {
  let clock = 0;
  let nextId = 1;
  const timers = new Map();
  const w = { sockets: [], live: new Set(), logs: [], cleared: 0, paired, failOpen: false, opensInstantly: true };

  const closeWith = (code) => ({
    connection: 'close',
    lastDisconnect: { error: code === undefined ? undefined : { output: { statusCode: code } } },
  });

  w.settle = async () => {
    for (let i = 0; i < 20; i++) await Promise.resolve();
  };

  w.advance = async (ms) => {
    const end = clock + ms;
    for (;;) {
      const due = [...timers.entries()].filter(([, t]) => t.at <= end).sort((a, b) => a[1].at - b[1].at)[0];
      if (!due) break;
      timers.delete(due[0]);
      clock = Math.max(clock, due[1].at);
      due[1].fn();
      await w.settle();
    }
    clock = end;
    await w.settle();
  };

  w.pendingTimers = () => timers.size;

  w.conn = createConnection({
    openSocket: async ({ onUpdate }) => {
      if (w.failOpen) throw new Error('no network');
      const s = {
        ended: false,
        emit: onUpdate,
        kill(code) {
          if (s.ended) return;
          s.ended = true;
          w.live.delete(s);
          onUpdate(closeWith(code));
        },
        end: () => s.kill(undefined),
        logout: async () => s.kill(401),
        login() {
          for (const other of [...w.live]) if (other !== s) other.kill(440);
          w.live.add(s);
          onUpdate({ connection: 'open' });
        },
      };
      w.sockets.push(s);
      queueMicrotask(() => {
        if (s.ended) return;
        if (!w.paired) onUpdate({ qr: `qr-${w.sockets.length}` });
        else if (w.opensInstantly) s.login();
      });
      return s;
    },
    clearAuth: () => {
      w.cleared += 1;
      w.paired = false;
    },
    log: (...a) => w.logs.push(a.join(' ')),
    now: () => clock,
    setTimer: (fn, ms) => {
      timers.set(nextId, { fn, at: clock + ms });
      return nextId++;
    },
    clearTimer: (id) => timers.delete(id),
    random: () => 0,
  });

  w.current = () => w.sockets.at(-1);
  return w;
}

test('the 28 December double click opens one session, not two', async () => {
  const w = world();
  await w.conn.start();
  await w.settle();
  w.current().kill(401); // the phone unlinked it
  assert.equal(w.conn.status().state, 'logged_out');
  const before = w.sockets.length;

  const [a, b] = await Promise.all([w.conn.requestConnect(), w.conn.requestConnect()]);
  await w.advance(2_000);
  await w.conn.requestConnect(); // and once more, two seconds later
  await w.settle();

  assert.equal(w.sockets.length - before, 1);
  assert.equal(a.joined, false);
  assert.equal(b.joined, true);
  assert.equal(w.conn.status().state, 'qr');

  // The phone scans; WhatsApp asks for one restart; then an hour passes quietly.
  w.paired = true;
  w.current().kill(515);
  await w.advance(3_600_000);
  assert.equal(w.conn.status().state, 'open');
  assert.equal(w.live.size, 1);
  assert.equal(w.sockets.length - before, 2);
});

test('fifty rapid clicks while disconnected still open one session', async () => {
  const w = world({ paired: false });
  await Promise.all(Array.from({ length: 50 }, () => w.conn.requestConnect()));
  await w.settle();
  assert.equal(w.sockets.length, 1);
});

test('a socket we dropped never reconnects by itself', async () => {
  const w = world();
  await w.conn.start();
  await w.settle();
  w.conn.stop();
  await w.advance(3_600_000);
  assert.equal(w.sockets.length, 1);
  assert.equal(w.pendingTimers(), 0);
});

test('a session open elsewhere is retried slowly, never in a tight loop', async () => {
  const w = world();
  await w.conn.start();
  await w.settle();

  // Another machine holds the session and takes it back one second after every login.
  const hour = 3600;
  for (let s = 0; s < hour; s++) {
    if (w.live.size) w.current().kill(440);
    await w.advance(1_000);
  }

  assert.ok(w.sockets.length <= 8, `${w.sockets.length} connections in an hour (it was ~900)`);
  assert.equal(w.conn.status().lastCode, 440);
});

test('connecting successfully for a moment does not reset the delay; staying up does', async () => {
  const w = world();
  await w.conn.start();
  await w.settle();
  w.current().kill(500);
  await w.advance(3_000);
  assert.equal(w.conn.status().state, 'open');
  w.current().kill(500);
  assert.equal(w.conn.status().retryInSeconds, 6);
  await w.advance(6_000);
  await w.advance(TIMING.stableAfterMs);
  w.current().kill(500);
  assert.equal(w.conn.status().retryInSeconds, 3);
});

test('an ordinary drop reconnects within seconds', async () => {
  const w = world();
  await w.conn.start();
  await w.settle();
  await w.advance(TIMING.stableAfterMs);
  w.current().kill(500);
  assert.equal(w.conn.status().state, 'connecting');
  await w.advance(3_000);
  assert.equal(w.conn.status().state, 'open');
});

test('no network: the delay grows to five minutes and it recovers alone', async () => {
  const w = world();
  w.failOpen = true;
  await w.conn.start();
  await w.advance(3_600_000);
  assert.ok(w.conn.status().retryInSeconds <= 300);
  w.failOpen = false;
  await w.advance(300_000);
  assert.equal(w.conn.status().state, 'open');
});

test('an unlinked phone is never retried, and only then are credentials wiped', async () => {
  const w = world();
  await w.conn.start();
  await w.settle();
  w.current().kill(401);
  await w.advance(3_600_000);
  assert.equal(w.sockets.length, 1);
  assert.equal(w.cleared, 0);
  await w.conn.requestConnect();
  assert.equal(w.cleared, 1);
});

test('asking to connect while connected changes nothing', async () => {
  const w = world();
  await w.conn.start();
  await w.settle();
  const r = await w.conn.requestConnect();
  assert.deepEqual(r, { state: 'open', joined: true });
  assert.equal(w.sockets.length, 1);
  assert.equal(w.cleared, 0);
});

test('the button interrupts a long wait instead of adding a second connection', async () => {
  const w = world();
  await w.conn.start();
  await w.settle();
  w.current().kill(440);
  await w.conn.requestConnect();
  await w.settle();
  assert.equal(w.conn.status().state, 'open');
  await w.advance(3_600_000);
  assert.equal(w.sockets.length, 2);
  assert.equal(w.live.size, 1);
});

test('unlinking wipes the credentials once and offers one new QR code', async () => {
  const w = world();
  await w.conn.start();
  await w.settle();
  await Promise.all([w.conn.logout(), w.conn.requestConnect()]);
  await w.settle();
  assert.equal(w.cleared, 1);
  assert.equal(w.conn.status().state, 'qr');
  assert.equal(w.sockets.length, 2);
});

test('a connection that hangs can be replaced after thirty seconds', async () => {
  const w = world();
  w.opensInstantly = false;
  await w.conn.start();
  await w.advance(TIMING.joinWindowMs);
  w.opensInstantly = true;
  await w.conn.requestConnect();
  await w.settle();
  assert.equal(w.sockets.length, 2);
  assert.equal(w.conn.status().state, 'open');
});
