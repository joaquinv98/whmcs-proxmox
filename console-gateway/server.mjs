import http from 'node:http';
import https from 'node:https';
import { createHash, createHmac, randomBytes, timingSafeEqual } from 'node:crypto';
import { readFileSync, readdirSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import path from 'node:path';

const ROOT = path.dirname(fileURLToPath(import.meta.url));
const COOKIE = '__Host-pveconsole';
const AUDIENCE = 'whmcs-proxmox-console';
const REVOKE_AUDIENCE = 'whmcs-proxmox-console-revoke';
const MAX_BODY = 8192;
const identifier = /^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/;
const fail = (status = 403) => Object.assign(new Error('Request rejected'), { status });

function integer(value, fallback, min, max) {
  const number = value ?? fallback;
  if (!Number.isSafeInteger(number) || number < min || number > max) throw new Error('Invalid numeric configuration');
  return number;
}

export function readConfig(env = process.env) {
  const raw = JSON.parse(readFileSync(env.GATEWAY_CONFIG, 'utf8'));
  const origin = new URL(raw.publicOrigin);
  if (origin.protocol !== 'https:' || origin.origin !== raw.publicOrigin) throw new Error('publicOrigin must be an HTTPS origin without a trailing slash');
  const secret = env.CONSOLE_SHARED_SECRET;
  if (typeof secret !== 'string' || Buffer.byteLength(secret) < 32) throw new Error('CONSOLE_SHARED_SECRET must contain at least 32 bytes');
  const listenHost = raw.listenHost ?? '127.0.0.1';
  if (!['127.0.0.1', '::1'].includes(listenHost)) throw new Error('Bind only to loopback behind the HTTPS reverse proxy');
  const servers = new Map();
  for (const [id, value] of Object.entries(raw.servers ?? {})) {
    const url = new URL(value.url);
    if (!identifier.test(id) || url.protocol !== 'https:' || url.username || url.password || url.search || url.hash || url.pathname !== '/') throw new Error('Invalid upstream server configuration');
    if (!Array.isArray(value.nodes) || !value.nodes.length || value.nodes.some(node => !identifier.test(node))) throw new Error('Every upstream requires an explicit node allowlist');
    const token = env[value.tokenEnv];
    if (typeof token !== 'string' || !/^[^\s=!]+@[^\s=!]+![^\s=]+=[^\s]+$/.test(token)) throw new Error('Invalid API token configuration');
    servers.set(id, { url, nodes: new Set(value.nodes), token, ca: value.caFile ? readFileSync(value.caFile) : undefined });
  }
  if (!servers.size) throw new Error('At least one upstream is required');
  return { publicOrigin: origin.origin, secret, servers, listenHost,
    listenPort: integer(raw.listenPort, 8080, 1, 65535),
    sessionSeconds: integer(raw.sessionSeconds, 900, 1, 900),
    maxSessions: integer(raw.maxSessions, 100, 1, 10000),
    maxSessionsPerService: integer(raw.maxSessionsPerService, 2, 1, 20),
    maxReplayEntries: integer(raw.maxReplayEntries, 10000, 100, 1000000),
  };
}

export function verifyGrant(token, secret, nowSeconds, startedSecond, audience) {
  if (typeof token !== 'string' || token.length > 4096 || !/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}$/.test(token)) throw fail();
  const [payload, signature] = token.split('.');
  const received = Buffer.from(signature, 'base64url');
  const expected = createHmac('sha256', secret).update(payload).digest();
  if (received.length !== expected.length || !timingSafeEqual(received, expected) || received.toString('base64url') !== signature) throw fail();
  let data;
  try { data = JSON.parse(Buffer.from(payload, 'base64url').toString('utf8')); } catch { throw fail(); }
  if (!data || data.v !== 1 || data.aud !== audience || typeof data.server !== 'string' || !identifier.test(data.server)
      || !Number.isSafeInteger(data.sub) || data.sub < 1
      || !Number.isSafeInteger(data.iat) || !Number.isSafeInteger(data.exp)
      || data.iat <= startedSecond || data.iat > nowSeconds || data.exp <= nowSeconds
      || data.exp <= data.iat || data.exp - data.iat > 60
      || typeof data.jti !== 'string' || !/^[a-f0-9]{32,128}$/.test(data.jti)) throw fail();
  if (audience === AUDIENCE && (typeof data.node !== 'string' || !identifier.test(data.node)
      || !Number.isSafeInteger(data.vmid) || data.vmid < 100 || data.vmid > 999999999)) throw fail();
  return data;
}

function upstreamOptions(target, resource, method, headers) {
  // Never forward client cookies, Authorization, Host, path, query or arbitrary headers.
  return { protocol: 'https:', hostname: target.url.hostname, port: target.url.port || 443,
    path: resource, method, ca: target.ca, rejectUnauthorized: true,
    headers: { Authorization: `PVEAPIToken=${target.token}`, ...headers }, agent: false };
}

async function createConsole(target, grant, signal) {
  const resource = `/api2/json/nodes/${grant.node}/qemu/${grant.vmid}/vncproxy`;
  return new Promise((resolve, reject) => {
    const request = https.request({ ...upstreamOptions(target, resource, 'POST', {
      'Content-Type': 'application/x-www-form-urlencoded', 'Content-Length': '11',
    }), signal }, response => {
      let body = '';
      response.on('data', chunk => {
        if (Buffer.byteLength(body) + chunk.length > 65536) request.destroy(fail(502));
        else body += chunk;
      });
      response.on('error', reject);
      response.on('end', () => {
        try {
          if (response.statusCode !== 200) throw fail(502);
          const { data } = JSON.parse(body);
          if (!data || !Number.isInteger(Number(data.port)) || Number(data.port) < 5900 || Number(data.port) > 5999
              || typeof data.ticket !== 'string' || !data.ticket.length || data.ticket.length > 4096
              || (data.password !== undefined && (typeof data.password !== 'string' || data.password.length > 4096))) throw fail(502);
          resolve({ port: Number(data.port), ticket: data.ticket, password: data.password ?? data.ticket });
        } catch { reject(fail(502)); }
      });
    });
    request.setTimeout(10000, () => request.destroy(fail(502)));
    const deadline = setTimeout(() => request.destroy(fail(502)), 10000);
    deadline.unref();
    request.once('close', () => clearTimeout(deadline));
    request.on('error', () => reject(fail(502)));
    request.end('websocket=1');
  });
}

async function readJSON(request) {
  if (request.headers['content-type']?.split(';')[0].trim() !== 'application/json') throw fail(415);
  if (Number(request.headers['content-length'] ?? 0) > MAX_BODY) throw fail(413);
  const chunks = [];
  let bytes = 0;
  for await (const chunk of request) {
    bytes += chunk.length;
    if (bytes > MAX_BODY) throw fail(413);
    chunks.push(chunk);
  }
  try { return JSON.parse(Buffer.concat(chunks).toString('utf8')); } catch { throw fail(400); }
}

function loadAssets() {
  const assets = new Map();
  const walk = (directory, prefix) => {
    for (const entry of readdirSync(directory, { withFileTypes: true })) {
      if (entry.isDirectory()) walk(path.join(directory, entry.name), `${prefix}${entry.name}/`);
      else if (entry.isFile() && /\.(js|css|html)$/.test(entry.name)) assets.set(`${prefix}${entry.name}`, readFileSync(path.join(directory, entry.name)));
    }
  };
  walk(path.join(ROOT, 'public'), '/');
  assets.set('/', assets.get('/index.html'));
  return assets;
}

export function createGateway(config, { now = Date.now } = {}) {
  const startedSecond = Math.floor(now() / 1000);
  // ponytail: one process owns replay/session state; use shared atomic storage before horizontal scaling.
  const consumed = new Map();
  const revoked = new Map();
  const sessions = new Map();
  const assets = loadAssets();
  const csp = `default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; connect-src 'self' ${config.publicOrigin.replace('https:', 'wss:')}; font-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'none'`;
  const common = { 'Cache-Control': 'no-store', 'Pragma': 'no-cache', 'X-Content-Type-Options': 'nosniff',
    'Referrer-Policy': 'no-referrer', 'Content-Security-Policy': csp, 'X-Frame-Options': 'DENY',
    'Strict-Transport-Security': 'max-age=31536000', 'Permissions-Policy': 'camera=(), microphone=(), geolocation=()' };
  const answer = (response, status, data) => { response.writeHead(status, { ...common, 'Content-Type': 'application/json' }); response.end(JSON.stringify(data)); };
  function closeSession(id) {
    const session = sessions.get(id);
    if (!session) return;
    sessions.delete(id);
    clearTimeout(session.timer);
    clearTimeout(session.connectionTimer);
    session.abort.abort();
    session.upstream?.destroy();
    session.client?.destroy();
  }
  function sweep() {
    const time = now();
    for (const [key, expiry] of consumed) if (expiry <= time) consumed.delete(key);
    for (const [key, record] of revoked) if (record.expires <= time) revoked.delete(key);
    for (const [id, session] of sessions) if (session.expires <= time) closeSession(id);
  }
  function consume(token, audience) {
    sweep();
    const grant = verifyGrant(token, config.secret, Math.floor(now() / 1000), startedSecond, audience);
    const target = config.servers.get(grant.server);
    if (!target || (audience === AUDIENCE && !target.nodes.has(grant.node))) throw fail();
    // Shared jti namespace: the same nonce cannot serve either purpose twice.
    if (consumed.has(grant.jti)) throw fail(409);
    if (consumed.size + revoked.size >= config.maxReplayEntries) throw fail(503);
    if (audience === AUDIENCE && grant.iat <= (revoked.get(`${grant.server}:${grant.sub}`)?.iat ?? 0)) throw fail();
    consumed.set(grant.jti, grant.exp * 1000);
    return { grant, target };
  }
  const server = http.createServer({ maxHeaderSize: 16384, requestTimeout: 15000, headersTimeout: 10000 }, async (request, response) => {
    try {
      if (request.method === 'POST' && request.url === '/api/revoke') {
        const { grant } = consume((await readJSON(request))?.grant, REVOKE_AUDIENCE);
        revoked.set(`${grant.server}:${grant.sub}`, { iat: Math.floor(now() / 1000), expires: now() + 60000 });
        for (const [id, session] of sessions) if (session.grant.server === grant.server && session.grant.sub === grant.sub) closeSession(id);
        answer(response, 200, { ok: true });
      } else if (request.method === 'POST' && request.url === '/api/launch') {
        if (request.headers.origin !== config.publicOrigin) throw fail();
        const { grant, target } = consume((await readJSON(request))?.grant, AUDIENCE);
        const count = [...sessions.values()].filter(s => s.grant.server === grant.server && s.grant.sub === grant.sub).length;
        if (sessions.size >= config.maxSessions || count >= config.maxSessionsPerService) throw fail(429);
        const id = randomBytes(16).toString('hex');
        const session = { grant, target, cookieSecret: randomBytes(32), expires: now() + config.sessionSeconds * 1000, abort: new AbortController(), used: false };
        sessions.set(id, session);
        session.timer = setTimeout(() => closeSession(id), config.sessionSeconds * 1000);
        session.timer.unref();
        const onClose = () => { if (!response.writableFinished) closeSession(id); };
        response.once('close', onClose);
        try {
          session.console = await createConsole(target, grant, session.abort.signal);
          if (!sessions.has(id) || session.expires <= now()) throw fail(410);
          session.connectionTimer = setTimeout(() => { if (!session.used) closeSession(id); }, 10000);
          session.connectionTimer.unref();
          response.setHeader('Set-Cookie', `${COOKIE}-${id}=${session.cookieSecret.toString('base64url')}; Path=/; Secure; HttpOnly; SameSite=Strict; Max-Age=${config.sessionSeconds}`);
          answer(response, 200, { wsPath: `/ws/${id}`, vncPassword: session.console.password, expires: Math.floor(session.expires / 1000) });
          delete session.console.password;
        } catch (error) { closeSession(id); throw error; }
      } else if (request.method === 'GET' && assets.has(request.url)) {
        const body = assets.get(request.url);
        const type = request.url.endsWith('.js') ? 'text/javascript' : request.url.endsWith('.css') ? 'text/css' : 'text/html';
        response.writeHead(200, { ...common, 'Content-Type': `${type}; charset=utf-8`, 'Content-Length': body.length });
        response.end(body);
      } else { answer(response, 404, { error: 'Not found' }); }
    } catch (error) {
      if (!response.destroyed && !response.headersSent) answer(response, error.status ?? 502, { error: 'Console request failed. Return to your service and launch a new console.' });
      else response.destroy();
    }
  });
  server.maxConnections = config.maxSessions + 100;
  server.on('clientError', (_error, socket) => { socket.end('HTTP/1.1 400 Bad Request\r\nConnection: close\r\n\r\n'); });
  server.on('upgrade', (request, socket, head) => {
    socket.on('error', () => {});
    let session;
    let id;
    const reject = (status = 403) => socket.end(`HTTP/1.1 ${status} Rejected\r\nConnection: close\r\n\r\n`);
    try {
      sweep();
      const route = /^\/ws\/([a-f0-9]{32})$/.exec(request.url ?? '');
      if (!route || request.method !== 'GET' || request.headers.origin !== config.publicOrigin
          || request.headers.upgrade?.toLowerCase() !== 'websocket' || request.headers['sec-websocket-version'] !== '13'
          || !/^[A-Za-z0-9+/]{22}==$/.test(request.headers['sec-websocket-key'] ?? '')) throw fail();
      id = route[1];
      const cookieName = `${COOKIE}-${id}=`;
      const cookies = (request.headers.cookie ?? '').split(';').map(item => item.trim()).filter(item => item.startsWith(cookieName));
      if (cookies.length !== 1) throw fail();
      const rawSecret = cookies[0].slice(cookieName.length);
      if (!/^[A-Za-z0-9_-]{43}$/.test(rawSecret)) throw fail();
      const cookieSecret = Buffer.from(rawSecret, 'base64url');
      session = sessions.get(id);
      if (!session?.console || session.used || session.expires <= now() || cookieSecret.length !== 32
          || !timingSafeEqual(cookieSecret, session.cookieSecret)) throw fail();
      session.used = true;
      clearTimeout(session.connectionTimer);
      session.client = socket;
      const key = request.headers['sec-websocket-key'];
      const expected = createHash('sha1').update(`${key}258EAFA5-E914-47DA-95CA-C5AB0DC85B11`).digest('base64');
      const protocols = (request.headers['sec-websocket-protocol'] ?? '').split(',').map(value => value.trim());
      const headers = { Connection: 'Upgrade', Upgrade: 'websocket', 'Sec-WebSocket-Version': '13', 'Sec-WebSocket-Key': key };
      if (protocols.includes('binary')) headers['Sec-WebSocket-Protocol'] = 'binary';
      const query = new URLSearchParams({ port: String(session.console.port), vncticket: session.console.ticket });
      const resource = `/api2/json/nodes/${session.grant.node}/qemu/${session.grant.vmid}/vncwebsocket?${query}`;
      const upstream = https.request({ ...upstreamOptions(session.target, resource, 'GET', headers), signal: session.abort.signal });
      session.upstream = upstream;
      upstream.setTimeout(10000, () => closeSession(id));
      const handshakeDeadline = setTimeout(() => closeSession(id), 10000);
      handshakeDeadline.unref();
      upstream.once('close', () => clearTimeout(handshakeDeadline));
      upstream.on('response', response => { response.resume(); closeSession(id); });
      upstream.on('error', () => closeSession(id));
      socket.on('close', () => closeSession(id));
      upstream.on('upgrade', (response, upstreamSocket, upstreamHead) => {
        clearTimeout(handshakeDeadline);
        session.upstream = upstreamSocket;
        upstreamSocket.on('error', () => closeSession(id));
        upstreamSocket.on('close', () => closeSession(id));
        if (!sessions.has(id) || response.headers['sec-websocket-accept'] !== expected
            || response.headers.upgrade?.toLowerCase() !== 'websocket'
            || response.headers['sec-websocket-extensions']
            || (response.headers['sec-websocket-protocol'] && (response.headers['sec-websocket-protocol'] !== 'binary' || !protocols.includes('binary')))) {
          closeSession(id); return;
        }
        upstreamSocket.setTimeout(0);
        socket.write(`HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ${expected}\r\n${response.headers['sec-websocket-protocol'] ? 'Sec-WebSocket-Protocol: binary\r\n' : ''}\r\n`);
        if (upstreamHead.length) socket.write(upstreamHead);
        if (head.length) upstreamSocket.write(head);
        // Node streams provide backpressure; WebSocket/RFB frames remain byte-for-byte unchanged.
        socket.pipe(upstreamSocket).pipe(socket);
      });
      upstream.end();
    } catch { reject(); }
  });
  const maintenance = setInterval(sweep, 1000);
  maintenance.unref();
  return { server, close: async () => {
    clearInterval(maintenance);
    for (const id of sessions.keys()) closeSession(id);
    server.closeAllConnections();
    await new Promise(resolve => server.close(resolve));
  } };
}

if (process.argv[1] && import.meta.url === pathToFileURL(path.resolve(process.argv[1])).href) {
  try {
    const config = readConfig();
    const gateway = createGateway(config);
    gateway.server.listen(config.listenPort, config.listenHost, () => console.log('Console gateway ready'));
    for (const signal of ['SIGINT', 'SIGTERM']) process.once(signal, () => gateway.close().then(() => process.exit(0)));
  } catch { console.error('Console gateway configuration invalid'); process.exitCode = 1; }
}
