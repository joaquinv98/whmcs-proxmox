import { test } from 'node:test';
import assert from 'node:assert/strict';
import http from 'node:http';
import https from 'node:https';
import { createHash, createHmac, randomBytes } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { readFileSync, mkdtempSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { once } from 'node:events';
import { createGateway, readConfig, verifyGrant } from '../server.mjs';

const secret = 'offline-test-shared-secret-32-bytes-minimum';
const origin = 'https://console.example.test';
// Generate a short-lived localhost fixture; no private keys are distributed.
const tlsDirectory = mkdtempSync(path.join(tmpdir(), 'whmcs-console-test-tls-'));
let cert, key;
try {
  const certFile = path.join(tlsDirectory, 'cert.pem');
  const keyFile = path.join(tlsDirectory, 'key.pem');
  execFileSync(process.env.OPENSSL_BIN || 'openssl', ['req', '-x509', '-newkey', 'rsa:2048',
    '-nodes', '-days', '2', '-subj', '/CN=localhost', '-addext', 'subjectAltName=DNS:localhost,IP:127.0.0.1',
    '-keyout', keyFile, '-out', certFile], { stdio: 'pipe' });
  cert = readFileSync(certFile);
  key = readFileSync(keyFile);
} finally {
  rmSync(tlsDirectory, { recursive: true, force: true });
}
const sign = value => {
  const body = Buffer.from(JSON.stringify(value)).toString('base64url');
  return `${body}.${createHmac('sha256', secret).update(body).digest('base64url')}`;
};
const listen = async server => { server.listen(0, '127.0.0.1'); await once(server, 'listening'); return server.address().port; };

async function setup(t, overrides = {}) {
  let timestamp = Date.UTC(2026, 8, 4, 12, 0, 0);
  const received = [];
  const sockets = new Set();
  const upstream = https.createServer({ key, cert }, async (request, response) => {
    const chunks = [];
    for await (const chunk of request) chunks.push(chunk);
    received.push({ url: request.url, method: request.method, headers: request.headers, body: Buffer.concat(chunks).toString() });
    if (overrides.responseDelay) await new Promise(resolve => setTimeout(resolve, overrides.responseDelay));
    response.writeHead(overrides.upstreamStatus ?? 200, { 'Content-Type': 'application/json' });
    response.end(JSON.stringify({ data: { port: 5901, ticket: 'PVEVNC:offline-console-ticket', ...(overrides.legacy ? {} : { password: 'temporary-rfb-challenge' }) } }));
  });
  upstream.on('upgrade', (request, socket, head) => {
    sockets.add(socket);
    socket.on('close', () => sockets.delete(socket));
    socket.on('error', () => {});
    received.push({ url: request.url, method: request.method, headers: request.headers });
    const accept = createHash('sha1').update(`${request.headers['sec-websocket-key']}258EAFA5-E914-47DA-95CA-C5AB0DC85B11`).digest('base64');
    socket.write(`HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ${overrides.badAccept ? 'wrong' : accept}\r\nSec-WebSocket-Protocol: binary\r\nX-Secret: MUST-NOT-FORWARD\r\nSet-Cookie: PVEAuthCookie=MUST-NOT-FORWARD\r\n\r\n`);
    if (overrides.banner) socket.write(overrides.banner);
    if (head.length) socket.write(head);
    socket.pipe(socket);
  });
  const upstreamPort = await listen(upstream);
  const config = { publicOrigin: origin, secret, sessionSeconds: 900, maxSessions: 100, maxSessionsPerService: 2, maxReplayEntries: 100,
    servers: new Map([['1', { url: new URL(`https://127.0.0.1:${upstreamPort}`), nodes: new Set(['node1']), token: 'console@pve!web=FAKE-API-TOKEN', ca: overrides.noCA ? undefined : cert }]]), ...overrides.config };
  const gateway = createGateway(config, { now: () => timestamp });
  const port = await listen(gateway.server);
  timestamp += 2000;
  t.after(async () => { await gateway.close(); for (const socket of sockets) socket.destroy(); upstream.closeAllConnections(); await new Promise(resolve => upstream.close(resolve)); });
  const grant = (changes = {}) => sign({ v: 1, aud: 'whmcs-proxmox-console', server: '1', sub: 123, node: 'node1', vmid: 101,
    iat: timestamp / 1000, exp: timestamp / 1000 + 60, jti: randomBytes(16).toString('hex'), ...changes });
  const request = (url, { method = 'POST', data, headers = {} } = {}) => new Promise((resolve, reject) => {
    const body = data === undefined ? '' : JSON.stringify(data);
    const req = http.request({ host: '127.0.0.1', port, path: url, method, headers: { 'Content-Type': 'application/json', Origin: origin, 'Content-Length': Buffer.byteLength(body), ...headers } }, response => {
      let text = '';
      response.on('data', chunk => text += chunk);
      response.on('end', () => resolve({ status: response.statusCode, headers: response.headers, text }));
    });
    req.on('error', reject);
    req.end(body);
  });
  const launch = token => request('/api/launch', { data: { grant: token ?? grant() } });
  const upgrade = (cookie, { url = `/ws/${/^__Host-pveconsole-([a-f0-9]{32})=/.exec(cookie)?.[1] ?? '0'.repeat(32)}`, headers = {} } = {}) => new Promise((resolve, reject) => {
    const req = http.request({ host: '127.0.0.1', port, path: url, headers: {
      Connection: 'Upgrade', Upgrade: 'websocket', 'Sec-WebSocket-Version': '13', 'Sec-WebSocket-Key': randomBytes(16).toString('base64'),
      'Sec-WebSocket-Protocol': 'binary', Cookie: cookie, Origin: origin, ...headers,
    } });
    req.on('upgrade', (response, socket, head) => { socket.on('error', () => {}); resolve({ response, socket, head }); });
    req.on('response', response => { response.resume(); resolve({ response }); });
    req.on('error', reject);
    req.end();
  });
  return { request, launch, upgrade, grant, received, sockets, advance: ms => timestamp += ms };
}

const cookieOf = result => result.headers['set-cookie'][0].split(';')[0];
const collect = (socket, head, size) => new Promise((resolve, reject) => {
  const chunks = head.length ? [head] : [];
  let length = head.length;
  const done = () => { socket.off('data', onData); socket.off('close', onClose); resolve(Buffer.concat(chunks)); };
  const onClose = () => reject(new Error('Socket closed before all expected bytes arrived'));
  const onData = chunk => { chunks.push(chunk); length += chunk.length; if (length >= size) done(); };
  socket.on('data', onData);
  socket.once('close', onClose);
  if (length >= size) done();
});

test('HMAC, audience, startup barrier, lifetime and shape reject tampering', () => {
  const base = { v: 1, aud: 'whmcs-proxmox-console', server: '1', sub: 1, node: 'n1', vmid: 100, iat: 102, exp: 162, jti: 'a'.repeat(32) };
  const verify = token => verifyGrant(token, secret, 103, 100, 'whmcs-proxmox-console');
  assert.equal(verify(sign(base)).vmid, 100);
  for (const changes of [{ v: 2 }, { aud: 'whmcs-proxmox-console-revoke' }, { sub: '1' }, { sub: 0 }, { iat: 100 }, { iat: 104 }, { exp: 103 }, { exp: 163 }, { jti: 'a' }, { vmid: 99 }, { vmid: '100' }, { server: '../../evil' }, { node: 'n1/api' }]) {
    assert.throws(() => verify(sign({ ...base, ...changes })), undefined, JSON.stringify(changes));
  }
  assert.throws(() => verify(sign(base).replace(/^./, 'A')));
  assert.throws(() => verify('bad'));
  assert.throws(() => verify(sign(base) + '='));
});

test('launch exchanges single-use grant for secure cookie; no general PVE credential or address is returned', async t => {
  const env = await setup(t);
  const grant = env.grant();
  const result = await env.launch(grant);
  assert.equal(result.status, 200);
  assert.match(result.headers['set-cookie'][0], /^__Host-pveconsole-[a-f0-9]{32}=[\w-]{43}; Path=\/; Secure; HttpOnly; SameSite=Strict; Max-Age=900$/);
  assert.deepEqual(Object.keys(JSON.parse(result.text)).sort(), ['expires', 'vncPassword', 'wsPath']);
  assert.match(JSON.parse(result.text).wsPath, /^\/ws\/[a-f0-9]{32}$/);
  assert.equal(JSON.parse(result.text).vncPassword, 'temporary-rfb-challenge');
  assert.doesNotMatch(result.text, /FAKE-API-TOKEN|PVEAuthCookie|PVEVNC|127\.0\.0\.1|console@pve/);
  assert.equal((await env.launch(grant)).status, 409);
  assert.equal(env.received.length, 1);
  assert.equal(env.received[0].headers.authorization, 'PVEAPIToken=console@pve!web=FAKE-API-TOKEN');
  assert.equal(env.received[0].body, 'websocket=1');
  assert.equal(env.received[0].url, '/api2/json/nodes/node1/qemu/101/vncproxy');
});

test('legacy PVE per-console ticket is used only as VNC challenge password', async t => {
  const env = await setup(t, { legacy: true });
  assert.equal(JSON.parse((await env.launch()).text).vncPassword, 'PVEVNC:offline-console-ticket');
});

test('allowlists, origins, paths, methods and request limits block API/open-proxy access', async t => {
  const env = await setup(t);
  assert.equal((await env.request('/api/launch', { data: { grant: env.grant() }, headers: { Origin: 'https://evil.test' } })).status, 403);
  assert.equal((await env.launch(env.grant({ server: 'unknown' }))).status, 403);
  assert.equal((await env.launch(env.grant({ node: 'othernode' }))).status, 403);
  for (const url of ['/api2/json/cluster/resources', '/ws?url=https://evil.test', '/api/launch?vmid=102', '/novnc/../server.mjs', 'https://evil.test/']) {
    assert.equal((await env.request(url, { method: 'GET' })).status, 404, url);
  }
  assert.equal((await env.request('/api/launch', { method: 'GET' })).status, 404);
  assert.equal((await env.request('/api/launch', { data: { grant: env.grant() }, headers: { 'Content-Type': 'text/plain' } })).status, 415);
  assert.equal((await env.request('/api/launch', { data: { grant: 'A'.repeat(9000) } })).status, 413);
  assert.equal(env.received.length, 0);
});

test('static content uses CSP/local noVNC and never serves configuration', async t => {
  const env = await setup(t);
  const page = await env.request('/', { method: 'GET' });
  assert.equal(page.status, 200);
  assert.equal(page.headers['cache-control'], 'no-store');
  assert.equal(page.headers['referrer-policy'], 'no-referrer');
  assert.match(page.headers['content-security-policy'], /frame-ancestors 'none'/);
  assert.match(page.headers['content-security-policy'], /script-src 'self'/);
  assert.equal((await env.request('/novnc/core/rfb.js', { method: 'GET' })).status, 200);
  assert.equal((await env.request('/config.example.json', { method: 'GET' })).status, 404);
});

test('WS strict origin/session checks, no header leaks, byte integrity and one upgrade only', async t => {
  const banner = randomBytes(133);
  const env = await setup(t, { banner });
  const launch = await env.launch();
  const cookie = cookieOf(launch);
  assert.equal((await env.upgrade(cookie, { headers: { Origin: 'https://evil.test' } })).response.statusCode, 403);
  assert.equal((await env.upgrade(cookie, { url: '/api2/json/nodes/node1/qemu/102/vncwebsocket' })).response.statusCode, 403);
  assert.equal((await env.upgrade('')).response.statusCode, 403);
  const { response, socket, head } = await env.upgrade(cookie, { headers: { Authorization: 'CLIENT-MUST-NOT-FORWARD', 'X-Target': 'https://evil.test', 'Sec-WebSocket-Extensions': 'permessage-deflate' } });
  assert.equal(response.statusCode, 101);
  assert.equal(response.headers['set-cookie'], undefined);
  assert.equal(response.headers['x-secret'], undefined);
  assert.equal(response.headers['sec-websocket-extensions'], undefined);
  const payload = randomBytes(512 * 1024 + 31);
  const expected = Buffer.concat([banner, payload]);
  const data = collect(socket, head, expected.length);
  for (let offset = 0; offset < payload.length; offset += 7919) socket.write(payload.subarray(offset, offset + 7919));
  assert.deepEqual(await data, expected);
  const record = env.received.at(-1);
  assert.equal(record.headers.authorization, 'PVEAPIToken=console@pve!web=FAKE-API-TOKEN');
  assert.equal(record.headers.cookie, undefined);
  assert.equal(record.headers['x-target'], undefined);
  assert.equal(record.headers['sec-websocket-extensions'], undefined);
  assert.match(record.url, /^\/api2\/json\/nodes\/node1\/qemu\/101\/vncwebsocket\?port=5901&vncticket=/);
  assert.equal((await env.upgrade(cookie)).response.statusCode, 403);
  const closed = once([...env.sockets][0], 'close');
  socket.destroy();
  await closed;
});

test('overlapping tabs are bound to their own VM and require independent cookie secrets', async t => {
  const env = await setup(t);
  const [first, second] = await Promise.all([env.launch(env.grant({ vmid: 101 })), env.launch(env.grant({ vmid: 102 }))]);
  const firstPath = JSON.parse(first.text).wsPath;
  const secondPath = JSON.parse(second.text).wsPath;
  const firstCookie = cookieOf(first);
  const secondCookie = cookieOf(second);
  assert.notEqual(firstPath, secondPath);
  assert.equal((await env.upgrade(secondCookie, { url: firstPath })).response.statusCode, 403);
  const forged = firstCookie.split('=')[0] + '=' + secondCookie.split('=')[1];
  assert.equal((await env.upgrade(forged, { url: firstPath })).response.statusCode, 403);
  // Browsers send every unexpired path=/ cookie. Explicit wsPath still selects the intended VM.
  const cookies = `${secondCookie}; ${firstCookie}`;
  const a = await env.upgrade(cookies, { url: firstPath });
  assert.equal(a.response.statusCode, 101);
  assert.match(env.received.at(-1).url, /\/qemu\/101\/vncwebsocket/);
  const b = await env.upgrade(cookies, { url: secondPath });
  assert.equal(b.response.statusCode, 101);
  assert.match(env.received.at(-1).url, /\/qemu\/102\/vncwebsocket/);
  a.socket.destroy(); b.socket.destroy();
});

test('upstream TLS is verified and failures never return upstream bodies/secrets', async t => {
  const env = await setup(t, { noCA: true });
  const response = await env.launch();
  assert.equal(response.status, 502);
  assert.doesNotMatch(response.text, /FAKE|PVEVNC|TOKEN|127\.0\.0\.1/);
  assert.equal(env.received.length, 0);
});

test('upstream HTTP failure consumes grant and frees capacity', async t => {
  const env = await setup(t, { upstreamStatus: 500, config: { maxSessions: 1 } });
  const token = env.grant();
  assert.equal((await env.launch(token)).status, 502);
  assert.equal((await env.launch(token)).status, 409);
  assert.equal((await env.launch()).status, 502);
});

test('bad upstream WebSocket handshake closes the connection and invalidates the session', async t => {
  const env = await setup(t, { badAccept: true });
  const cookie = cookieOf(await env.launch());
  await assert.rejects(env.upgrade(cookie));
  assert.equal((await env.upgrade(cookie)).response.statusCode, 403);
});

test('upstream disconnect closes the browser and prevents reconnect', async t => {
  const env = await setup(t);
  const cookie = cookieOf(await env.launch());
  const { socket } = await env.upgrade(cookie);
  const closed = once(socket, 'close');
  for (const upstreamSocket of env.sockets) upstreamSocket.destroy();
  await closed;
  assert.equal((await env.upgrade(cookie)).response.statusCode, 403);
});

test('full replay registry refuses new grants without evicting live records', async t => {
  const env = await setup(t, { config: { maxReplayEntries: 2 } });
  const first = env.grant();
  assert.equal((await env.launch(first)).status, 200);
  assert.equal((await env.launch()).status, 200);
  assert.equal((await env.launch(env.grant({ sub: 456 }))).status, 503);
  assert.equal((await env.launch(first)).status, 409);
  env.advance(60000);
  assert.equal((await env.launch(env.grant({ sub: 456 }))).status, 200);
});

test('session timer actively destroys open upstream and client sockets', async t => {
  const env = await setup(t, { config: { sessionSeconds: 1 } });
  const cookie = cookieOf(await env.launch());
  const { socket } = await env.upgrade(cookie);
  await once(socket, 'close');
  assert.equal((await env.upgrade(cookie)).response.statusCode, 403);
});

test('expired launch/session, global and service capacity fail closed', async t => {
  const env = await setup(t, { config: { maxSessions: 2, maxSessionsPerService: 1 } });
  const expired = env.grant();
  env.advance(60000);
  assert.equal((await env.launch(expired)).status, 403);
  const cookie = cookieOf(await env.launch());
  assert.equal((await env.launch()).status, 429);
  assert.equal((await env.launch(env.grant({ sub: 456 }))).status, 200);
  assert.equal((await env.launch(env.grant({ sub: 789 }))).status, 429);
  env.advance(900000);
  assert.equal((await env.upgrade(cookie)).response.statusCode, 403);
  assert.equal((await env.launch()).status, 200);
});

test('signed revocation closes matching sockets, rejects cross-purpose and outstanding grants', async t => {
  const env = await setup(t);
  const cookie = cookieOf(await env.launch());
  const { socket } = await env.upgrade(cookie);
  const outstanding = env.grant();
  const revoke = env.grant({ aud: 'whmcs-proxmox-console-revoke' });
  assert.equal((await env.launch(revoke)).status, 403);
  assert.equal((await env.request('/api/revoke', { data: { grant: env.grant() } })).status, 403);
  const closed = once(socket, 'close');
  assert.equal((await env.request('/api/revoke', { data: { grant: revoke }, headers: { Origin: '' } })).status, 200);
  await closed;
  assert.equal((await env.launch(outstanding)).status, 403);
  assert.equal((await env.request('/api/revoke', { data: { grant: revoke } })).status, 409);
  env.advance(1000);
  assert.equal((await env.launch()).status, 200);
});

test('revocation aborts an in-flight vncproxy exchange and preserves the cached issuance cutoff', async t => {
  const env = await setup(t, { responseDelay: 100 });
  const original = env.grant();
  const pendingLaunch = env.launch(original);
  for (let count = 0; env.received.length === 0 && count < 100; count++) await new Promise(resolve => setTimeout(resolve, 2));
  assert.equal(env.received.length, 1);
  const outstanding = env.grant();
  const revoke = env.grant({ aud: 'whmcs-proxmox-console-revoke' });
  assert.equal((await env.request('/api/revoke', { data: { grant: revoke } })).status, 200);
  const aborted = await pendingLaunch;
  assert.equal(aborted.status, 502);
  assert.equal(aborted.headers['set-cookie'], undefined);
  assert.equal((await env.launch(outstanding)).status, 403);
  env.advance(59000);
  assert.equal((await env.launch(outstanding)).status, 403);
  env.advance(1000);
  assert.equal((await env.launch(outstanding)).status, 403);
  assert.equal((await env.launch()).status, 200);
});

test('configuration rejects non-HTTPS upstreams and non-loopback listeners', () => {
  const temp = mkdtempSync(path.join(tmpdir(), 'console-gateway-test-'));
  try {
    const filename = path.join(temp, 'config.json');
    const base = { publicOrigin: origin, servers: { '1': { url: 'https://pve.example.test:8006', nodes: ['node1'], tokenEnv: 'TOKEN' } } };
    const env = { GATEWAY_CONFIG: filename, CONSOLE_SHARED_SECRET: secret, TOKEN: 'console@pve!test=fake' };
    writeFileSync(filename, JSON.stringify(base));
    assert.equal(readConfig(env).sessionSeconds, 900);
    for (const bad of [{ ...base, listenHost: '0.0.0.0' }, { ...base, publicOrigin: 'http://console.example.test' }, { ...base, sessionSeconds: 901 }, { ...base, servers: { '1': { ...base.servers['1'], url: 'http://pve.example.test' } } }, { ...base, servers: { '1': { ...base.servers['1'], url: 'https://pve.example.test/api2' } } }]) {
      writeFileSync(filename, JSON.stringify(bad));
      assert.throws(() => readConfig(env));
    }
  } finally { rmSync(temp, { recursive: true }); }
});

test('vendored noVNC files match the pinned official source manifest', () => {
  const manifest = JSON.parse(readFileSync(new URL('../novnc-manifest.json', import.meta.url)));
  assert.equal(manifest.version, '1.6.0');
  assert.equal(manifest.commit, 'a8dfd6a3ea3c74244f5ebdaa5a7f1023007a7820');
  for (const [file, hash] of Object.entries(manifest.sha256)) {
    assert.equal(createHash('sha256').update(readFileSync(new URL(`../public/novnc/${file}`, import.meta.url))).digest('hex'), hash, file);
  }
});
