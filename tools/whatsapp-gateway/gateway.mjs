/**
 * Minimal send-only WhatsApp gateway.
 *
 * Speaks the same HTTP contract as Evolution API — POST /message/sendText/:instance with
 * an `apikey` header — so App\Support\WhatsApp works against either without a code change.
 * That is deliberate: test with this, swap to Evolution later (or never) by changing one
 * env var.
 *
 * Send-only on purpose. It registers no message handler, joins no groups and exposes no
 * read endpoints. The school sends absence notices; nothing else needs to exist, and every
 * capability the gateway does not have is one that cannot be abused if the key leaks.
 */
import { createServer } from 'node:http';
import { mkdirSync, readdirSync, readFileSync, rmSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import makeWASocket, {
  useMultiFileAuthState,
  fetchLatestBaileysVersion,
} from '@whiskeysockets/baileys';
import qrcode from 'qrcode-terminal';
import QRImage from 'qrcode';
import { createConnection } from './connection.mjs';

/*
 * Fall back to the application's own EVOLUTION_API_KEY when GATEWAY_API_KEY is not set.
 *
 * These two values MUST match — the app sends one as its `apikey` header and this process
 * checks the other — and keeping them in sync by hand is a job nobody remembers doing. The
 * failure it produces is not obviously a key problem either: the gateway runs, /health is
 * fine, and every send comes back 401.
 *
 * It also makes `npm start` work on a dev machine with no exports at all, which is the
 * difference between a service that gets restarted after a reboot and one that quietly
 * stays down while messages pile up. Docker passes GATEWAY_API_KEY explicitly and never
 * reaches this.
 */
function apiKeyFromProjectEnv() {
  try {
    const here = dirname(fileURLToPath(import.meta.url));
    const contents = readFileSync(join(here, '..', '..', '.env'), 'utf8');
    const match = contents.match(/^EVOLUTION_API_KEY=(.*)$/m);

    return match ? match[1].trim().replace(/^["']|["']$/g, '') : null;
  } catch {
    // No .env next to the project — a container, or the folder copied somewhere else.
    return null;
  }
}

const PORT = Number(process.env.PORT || 8080);
const BIND = process.env.BIND || '127.0.0.1';
const DEV_API_KEY = 'local-dev-key';
const API_KEY = process.env.GATEWAY_API_KEY || apiKeyFromProjectEnv() || DEV_API_KEY;
const INSTANCE = process.env.INSTANCE || 'tikoschool';
const AUTH_DIR = process.env.AUTH_DIR || './auth';
const DRY_RUN = process.env.DRY_RUN === '1';

mkdirSync(AUTH_DIR, { recursive: true });

/*
 * WhatsApp's protocol version, asked once and remembered. It used to be fetched from the
 * internet on every single reconnect, which made each retry slower and one more thing that
 * could fail.
 */
let version = null;

async function openSocket({ onUpdate, isCurrent }) {
  const { state: auth, saveCreds } = await useMultiFileAuthState(AUTH_DIR);
  version ??= (await fetchLatestBaileysVersion()).version;

  const sock = makeWASocket({
    version,
    auth,
    // Never mark the school's account as online: it would make staff phones show the
    // number as "active" and, more importantly, trigger read receipts on parent replies.
    markOnlineOnConnect: false,
    syncFullHistory: false,
  });

  // A dropped socket must not write its credentials over the ones that replaced them.
  sock.ev.on('creds.update', () => {
    if (isCurrent()) return saveCreds();
  });
  sock.ev.on('connection.update', onUpdate);

  return sock;
}

// Every rule about when to connect, reconnect or give up lives in connection.mjs.
const wa = createConnection({
  openSocket,
  clearAuth: clearAuthDir,
  onQr: (qr) => {
    console.log('\n[wa] Scan this with the school phone: WhatsApp > Linked devices\n');
    qrcode.generate(qr, { small: true });
  },
});

const status = () =>
  DRY_RUN ? { state: 'open', qr: null, lastCode: null, failures: 0, retryInSeconds: null } : wa.status();

/*
 * Empty the credentials directory WITHOUT removing the directory itself.
 *
 * The obvious version — rmSync(AUTH_DIR, {recursive:true}) then mkdirSync — works on a
 * laptop and fails in production with EBUSY, because under Docker AUTH_DIR is a volume
 * mount point and a container cannot unlink its own mount. That failure is invisible
 * locally: `./auth` is an ordinary directory there. It turned both /logout and /connect
 * into 500s on the server while passing every local test.
 */
function clearAuthDir() {
  mkdirSync(AUTH_DIR, { recursive: true });

  for (const entry of readdirSync(AUTH_DIR)) {
    rmSync(join(AUTH_DIR, entry), { recursive: true, force: true });
  }
}

const json = (res, code, body) => {
  res.writeHead(code, { 'content-type': 'application/json' });
  res.end(JSON.stringify(body));
};

const readBody = (req) =>
  new Promise((resolve, reject) => {
    let raw = '';
    req.on('data', (c) => {
      raw += c;
      if (raw.length > 1e6) reject(new Error('body too large'));
    });
    req.on('end', () => {
      try {
        resolve(raw ? JSON.parse(raw) : {});
      } catch {
        reject(new Error('invalid JSON'));
      }
    });
  });

const server = createServer(async (req, res) => {
  const url = new URL(req.url, `http://${req.headers.host}`);

  if (req.method === 'GET' && url.pathname === '/health') {
    const { state, qr, lastCode, failures, retryInSeconds } = status();

    return json(res, 200, { state, instance: INSTANCE, hasQr: Boolean(qr), lastCode, failures, retryInSeconds });
  }

  /*
   * The QR as data, for the admin screen inside the app to render.
   *
   * Authenticated like the send endpoint: the QR is a credential — anyone who scans it
   * links THEIR device to the school's WhatsApp account and can then read every
   * conversation on it. It must never be readable without the key.
   */
  if (req.method === 'GET' && url.pathname === '/qr.json') {
    if (req.headers.apikey !== API_KEY) return json(res, 401, { message: 'bad apikey' });

    const { state, qr: lastQr } = status();
    const payload = { state, instance: INSTANCE, qr: null };
    if (state !== 'open' && lastQr) {
      payload.qr = await QRImage.toDataURL(lastQr, { width: 320, margin: 2 });
    }

    return json(res, 200, payload);
  }

  // The QR as a scannable image, refreshed on its own because WhatsApp expires each code
  // after about twenty seconds. Open it in a browser and point the phone at the screen.
  if (req.method === 'GET' && url.pathname === '/qr') {
    const { state, qr: lastQr } = status();
    if (state === 'open') {
      res.writeHead(200, { 'content-type': 'text/html' });
      return res.end('<body style="font:16px sans-serif;padding:2rem">Already connected. Nothing to scan.</body>');
    }
    if (!lastQr) {
      res.writeHead(200, { 'content-type': 'text/html' });
      return res.end('<meta http-equiv="refresh" content="1"><body style="font:16px sans-serif;padding:2rem">Waiting for the QR code…</body>');
    }
    const dataUrl = await QRImage.toDataURL(lastQr, { width: 320, margin: 2 });
    res.writeHead(200, { 'content-type': 'text/html' });
    return res.end(
      `<meta http-equiv="refresh" content="15">
       <body style="font:16px sans-serif;padding:2rem;text-align:center">
         <p><b>WhatsApp &gt; Linked devices &gt; Link a device</b></p>
         <img src="${dataUrl}" alt="QR">
         <p style="color:#666">Refreshes automatically. State: ${state}</p>
       </body>`
    );
  }

  /*
   * Unlink the phone, on purpose.
   *
   * Needed so an administrator can hand the account to a different phone, or cut a
   * suspected leak, without SSH. Deliberately destructive: it tells WhatsApp to drop the
   * pairing AND deletes the local credentials, because leaving stale creds behind means
   * the next start silently tries to resume a session the phone has already forgotten.
   */
  if (req.method === 'POST' && url.pathname === '/logout') {
    if (req.headers.apikey !== API_KEY) return json(res, 401, { message: 'bad apikey' });

    if (DRY_RUN) return json(res, 200, { state: 'open' });

    try {
      const { state } = await wa.logout();
      console.log('[wa] logged out — a new QR will follow');

      return json(res, 200, { state });
    } catch (e) {
      return json(res, 500, { message: 'could not restart after logout: ' + e.message });
    }
  }

  /*
   * Ask for a QR code.
   *
   * The counterpart to /logout, and the endpoint whose absence left the admin screen with
   * nothing to click: once WhatsApp revoked the pairing, the gateway sat in logged_out
   * forever — no QR, no reconnect, no recovery short of redeploying the container.
   *
   * Safe to call twice: a request that arrives while a session is already being opened joins
   * it. That was not always so — see connection.mjs for what a double click used to cost.
   */
  if (req.method === 'POST' && url.pathname === '/connect') {
    if (req.headers.apikey !== API_KEY) return json(res, 401, { message: 'bad apikey' });

    if (DRY_RUN) return json(res, 200, { state: 'open', message: 'already connected' });

    try {
      const { state, joined } = await wa.requestConnect();
      console.log(joined ? `[wa] connect requested — already ${state}` : '[wa] reconnect requested — a QR will follow shortly');

      return json(res, 200, state === 'open' ? { state, message: 'already connected' } : { state });
    } catch (e) {
      return json(res, 500, { message: 'could not start a new session: ' + e.message });
    }
  }

  const match = url.pathname.match(/^\/message\/sendText\/([\w-]+)$/);
  if (req.method === 'POST' && match) {
    // Constant-ish time is overkill for a LAN service, but an unauthenticated send
    // endpoint is a spam relay pointed at the school's own number.
    if (req.headers.apikey !== API_KEY) return json(res, 401, { message: 'bad apikey' });
    if (match[1] !== INSTANCE) return json(res, 404, { message: 'unknown instance' });

    let body;
    try {
      body = await readBody(req);
    } catch (e) {
      return json(res, 400, { message: e.message });
    }

    const number = String(body.number || '').replace(/\D/g, '');
    const text = String(body.text || '');
    if (!number || !text) return json(res, 400, { message: 'number and text are required' });

    const { state } = status();
    if (state !== 'open') return json(res, 503, { message: `not connected (state: ${state})` });

    if (DRY_RUN) {
      console.log(`[wa] DRY_RUN accepted -> ${number.slice(0, 4)}***  ${text.length} chars`);
      return json(res, 201, { key: { id: 'dry-run' } });
    }

    try {
      const sent = await wa.socket().sendMessage(`${number}@s.whatsapp.net`, { text });
      console.log(`[wa] sent -> ${number.slice(0, 4)}***`);
      return json(res, 201, { key: sent?.key });
    } catch (e) {
      console.error('[wa] send failed', e?.message);
      return json(res, 502, { message: e?.message || 'send failed' });
    }
  }

  json(res, 404, { message: 'not found' });
});

/*
 * Loopback by default. This process can message every parent in the school; it has no
 * business listening on a public interface.
 *
 * BIND exists for one case: inside Docker, where 127.0.0.1 is the container's own loopback
 * and the PHP container cannot reach it at all. There the address that matters is the
 * compose network, and the service is `expose`d rather than published, so it is still
 * unreachable from outside the host.
 *
 * The API key is the only thing standing between whoever can reach this port and the
 * school's WhatsApp account, so binding wider than loopback while still using the built-in
 * development key is refused rather than warned about.
 */
if (BIND !== '127.0.0.1' && API_KEY === DEV_API_KEY) {
  console.error('[wa] refusing to start: GATEWAY_API_KEY must be set when BIND is not 127.0.0.1');
  process.exit(1);
}

server.listen(PORT, BIND, () => {
  console.log(`[wa] listening on http://${BIND}:${PORT}  instance=${INSTANCE}  dry_run=${DRY_RUN}`);

  if (DRY_RUN) {
    console.log('[wa] DRY_RUN — no WhatsApp connection, sends are accepted and discarded');
    return;
  }

  wa.start();
});

// Leave cleanly on a service restart, so the next process does not have to evict this one.
for (const signal of ['SIGTERM', 'SIGINT']) {
  process.on(signal, () => {
    wa.stop();
    server.close();
    setTimeout(() => process.exit(0), 500);
  });
}
