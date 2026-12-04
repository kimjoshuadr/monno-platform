/**
 * Stand-in for the Ganap API used by tests/ganap/ganap.spec.ts.
 *
 * `POST /v1/checkout` verifies the HMAC signature the app sends and answers with
 * the redirect shape a test hook asked for. The spec starts this itself; run it
 * standalone with `node e2e/tests/ganap/ganap-stub.mjs`.
 */
import http from 'node:http';
import { createHmac } from 'node:crypto';

const PORT = Number(process.env.GANAP_STUB_PORT ?? 8099);

const QR_PAYLOAD_PREFIX = '00020101021228';
const TEST_PLACEHOLDER_PREFIX = 'GANAP-TEST-DO-NOT-PAY:';
const QR_IMAGE =
  'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

const MINIMUM_AMOUNT = 200;
const MODES = ['url', 'qr_payload', 'qr_image', 'test'];

/** projectUuid → checkout secret. Populated by the spec through `POST /__project`. */
const projects = new Map();

let mode = 'qr_payload';
let lastCheckout = null;
let referenceCounter = 0;

const sign = (rawBody, secret) => createHmac('sha256', secret).update(rawBody).digest('hex');

const readRawBody = (request) =>
  new Promise((resolve, reject) => {
    const chunks = [];
    request.on('data', (chunk) => chunks.push(chunk));
    request.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')));
    request.on('error', reject);
  });

const json = (response, status, payload) => {
  const body = JSON.stringify(payload);
  response.writeHead(status, {
    'Content-Type': 'application/json',
    'Content-Length': Buffer.byteLength(body),
  });
  response.end(body);
};

const nextReference = () => {
  referenceCounter += 1;
  return `GANAP-E2E-${Date.now().toString(36)}-${referenceCounter}`;
};

const redirectUrlFor = (referenceNumber) => {
  switch (mode) {
    case 'url':
      return `http://localhost:${PORT}/hosted/${referenceNumber}`;
    case 'qr_image':
      return QR_IMAGE;
    case 'test':
      return `${TEST_PLACEHOLDER_PREFIX}${referenceNumber}`;
    case 'qr_payload':
    default:
      return `${QR_PAYLOAD_PREFIX}${referenceNumber}`;
  }
};

const hostedPage = (referenceNumber) => `<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Ganap hosted checkout</title>
<style>body{font-family:system-ui,sans-serif;margin:0;display:grid;place-items:center;height:100vh;background:#f6f6f7}
main{padding:32px;border-radius:16px;background:#fff;box-shadow:0 8px 32px rgba(0,0,0,.08);text-align:center}
h1{font-size:20px;margin:0 0 8px}code{background:#f1f3f5;padding:2px 6px;border-radius:6px}</style>
</head>
<body><main><h1>Ganap hosted checkout</h1>
<p>Reference <code id="reference">${referenceNumber}</code></p>
<p>This page stands in for the real GCash / Maya page in tests.</p>
</main></body></html>`;

const handle = async (request, response) => {
  const url = new URL(request.url, `http://localhost:${PORT}`);
  const path = url.pathname;

  if (request.method === 'POST' && path === '/__project') {
    const { projectUuid, checkoutSecret } = JSON.parse(await readRawBody(request));
    projects.set(projectUuid, checkoutSecret);
    return json(response, 200, { ok: true });
  }

  if (request.method === 'POST' && path === '/__mode') {
    const { mode: requested } = JSON.parse(await readRawBody(request));
    if (!MODES.includes(requested)) {
      return json(response, 422, { error: 'unknown_mode' });
    }
    mode = requested;
    return json(response, 200, { mode });
  }

  if (request.method === 'POST' && path === '/__reset') {
    projects.clear();
    lastCheckout = null;
    referenceCounter = 0;
    mode = 'qr_payload';
    return json(response, 200, { ok: true });
  }

  if (request.method === 'GET' && path === '/__last') {
    return json(response, 200, lastCheckout ?? {});
  }

  if (request.method === 'POST' && path === '/v1/checkout') {
    const rawBody = await readRawBody(request);
    let body = {};
    try {
      body = JSON.parse(rawBody);
    } catch {
      body = {};
    }

    const secret = projects.get(body.projectUuid);
    const signature = request.headers['x-ganap-signature'] ?? '';
    const signatureValid = typeof secret === 'string' && signature === sign(rawBody, secret);

    lastCheckout = { body, rawBody, headers: request.headers, signatureValid };

    if (!signatureValid) {
      return json(response, 401, { error: 'unauthorized' });
    }

    if (!(Number(body.amount) >= MINIMUM_AMOUNT)) {
      return json(response, 422, { error: 'amount_below_minimum' });
    }

    const referenceNumber = nextReference();
    lastCheckout = { ...lastCheckout, referenceNumber, mode };

    return json(response, 200, { referenceNumber, redirectUrl: redirectUrlFor(referenceNumber) });
  }

  if (request.method === 'GET' && path.startsWith('/hosted/')) {
    const referenceNumber = path.slice('/hosted/'.length);
    const html = hostedPage(referenceNumber);
    response.writeHead(200, {
      'Content-Type': 'text/html; charset=utf-8',
      'Content-Length': Buffer.byteLength(html),
    });
    return response.end(html);
  }

  return json(response, 404, { error: 'not_found' });
};

const server = http.createServer((request, response) => {
  handle(request, response).catch((error) => {
    process.stderr.write(`ganap stub request failed: ${error?.stack ?? error}\n`);
    json(response, 500, { error: 'stub_failure' });
  });
});

server.listen(PORT, () => {
  process.stdout.write(`ganap stub listening on ${PORT} (mode: ${mode})\n`);
});

for (const signal of ['SIGINT', 'SIGTERM']) {
  process.on(signal, () => server.close(() => process.exit(0)));
}
