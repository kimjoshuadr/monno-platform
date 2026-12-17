import { spawn, type ChildProcess } from 'node:child_process';
import { execFileSync } from 'node:child_process';
import { createHmac } from 'node:crypto';
import { fileURLToPath } from 'node:url';
import type { APIRequestContext, Page } from '@playwright/test';
import { test, expect } from '../../fixtures';
import { CheckoutPage } from '../../pages/checkout.page';
import { OrderPage } from '../../pages/order.page';
import { OrganizerPage } from '../../pages/organizer.page';
import { completePublicOrder, getPublicOrder } from '../../api/public-client';
import {
  createDraftEventWithTicket,
  createLiveEventWithProduct,
  createReservedOrder,
  type SeededEvent,
} from '../../api/factory';
import type { ApiClient } from '../../api/api-client';
import { uniqueEmail, uniqueName } from '../../utils/unique';

const STUB_PORT = Number(process.env.GANAP_STUB_PORT ?? 8099);
const STUB_URL = `http://127.0.0.1:${STUB_PORT}`;
const DATABASE_URL = process.env.E2E_DATABASE_URL ?? '';

const PROJECT_UUID = 'e2e00000-0000-4000-8000-000000000001';
const CHECKOUT_SECRET = 'ganap-e2e-checkout-secret';
const WEBHOOK_SECRET = 'ganap-e2e-webhook-secret';

const OTHER_PROJECT_UUID = 'e2e00000-0000-4000-8000-000000000002';
const OTHER_CHECKOUT_SECRET = 'ganap-e2e-checkout-secret-b';
const OTHER_WEBHOOK_SECRET = 'ganap-e2e-webhook-secret-b';

const FRESH_PROJECT_UUID = 'e2e00000-0000-4000-8000-0000000000aa';
const FRESH_CHECKOUT_SECRET = 'ganap-e2e-checkout-secret-aa';
const FRESH_WEBHOOK_SECRET = 'ganap-e2e-webhook-secret-aa';

const OFFLINE_PAYMENT_INSTRUCTIONS = 'Pay by bank transfer to account 12345678 within 5 days.';
const GANAP_MINIMUM_ORDER_TOTAL = 200;

type StubMode = 'url' | 'qr_payload' | 'qr_image' | 'test';

interface StubCheckout {
  body: {
    amount?: number;
    projectUuid?: string;
    idempotencyKey?: string;
    externalReference?: string;
    customerEmail?: string;
  };
  rawBody?: string;
  headers?: Record<string, string>;
  signatureValid?: boolean;
  referenceNumber?: string;
  mode?: StubMode;
}

interface GanapCredentials {
  projectUuid: string;
  checkoutSecret: string;
  webhookSecret: string;
}

let stubProcess: ChildProcess | null = null;

const stubCredentials = (): GanapCredentials => ({
  projectUuid: PROJECT_UUID,
  checkoutSecret: CHECKOUT_SECRET,
  webhookSecret: WEBHOOK_SECRET,
});

const stubIsRunning = (): boolean => stubProcess !== null && stubProcess.exitCode === null;

const stubAnswers = async (attempts: number): Promise<boolean> => {
  for (let attempt = 0; attempt < attempts; attempt += 1) {
    try {
      const response = await fetch(`${STUB_URL}/__last`);
      if (response.ok) {
        return true;
      }
    } catch {
      // retried below
    }
    await new Promise((resolve) => setTimeout(resolve, 100));
  }

  return false;
};

const startStub = async (): Promise<void> => {
  if (await stubAnswers(stubIsRunning() ? 60 : 3)) {
    return;
  }

  const script = fileURLToPath(new URL('./ganap-stub.mjs', import.meta.url));
  stubProcess = spawn(process.execPath, [script], {
    stdio: ['ignore', 'pipe', 'pipe'],
    env: { ...process.env, GANAP_STUB_PORT: String(STUB_PORT) },
  });
  stubProcess.stdout?.on('data', (chunk: Buffer) => process.stdout.write(`[ganap-stub] ${chunk}`));
  stubProcess.stderr?.on('data', (chunk: Buffer) => process.stderr.write(`[ganap-stub] ${chunk}`));
  stubProcess.once('exit', (code, signal) => process.stdout.write(`[ganap-stub] exited (${code ?? signal})\n`));

  if (!(await stubAnswers(60))) {
    throw new Error(`The Ganap stub is not answering on ${STUB_URL}`);
  }
};

const stopStub = async (): Promise<void> => {
  const child = stubProcess;
  stubProcess = null;

  if (!child || child.exitCode !== null) {
    return;
  }

  const exited = new Promise((resolve) => child.once('exit', resolve));
  child.kill('SIGTERM');
  await Promise.race([exited, new Promise((resolve) => setTimeout(resolve, 3_000))]);
  if (child.exitCode === null) {
    child.kill('SIGKILL');
  }
};

process.once('exit', () => {
  if (stubIsRunning()) {
    stubProcess?.kill('SIGKILL');
  }
});

const stubFetch = async (path: string, init?: RequestInit): Promise<Response> => fetch(`${STUB_URL}${path}`, init);

const registerProject = async (credentials: GanapCredentials): Promise<void> => {
  const response = await stubFetch('/__project', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({
      projectUuid: credentials.projectUuid,
      checkoutSecret: credentials.checkoutSecret,
    }),
  });
  expect(response.ok, 'the Ganap stub should accept a project registration').toBeTruthy();
};

const setStubMode = async (mode: StubMode): Promise<void> => {
  const response = await stubFetch('/__mode', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ mode }),
  });
  expect(response.ok, `the Ganap stub should accept mode ${mode}`).toBeTruthy();
};

const lastCheckout = async (): Promise<StubCheckout> => {
  const response = await stubFetch('/__last');
  expect(response.ok).toBeTruthy();
  return (await response.json()) as StubCheckout;
};

const signatureOf = (rawBody: string, secret: string): string => createHmac('sha256', secret).update(rawBody).digest('hex');

const configureGanapAccount = async (
  api: ApiClient,
  organizerId: number,
  credentials: GanapCredentials = stubCredentials(),
): Promise<void> => {
  const account = await api.updateGanapAccount(organizerId, {
    checkout_project_uuid: credentials.projectUuid,
    checkout_secret: credentials.checkoutSecret,
    webhook_secret: credentials.webhookSecret,
  });

  expect(account.configured, `organizer ${organizerId} should be Ganap-configured`).toBe(true);
  await registerProject(credentials);
};

const enableGanapPayments = async (api: ApiClient, eventId: number): Promise<void> => {
  await api.updateEventSettings(eventId, {
    payment_providers: ['GANAP', 'OFFLINE'],
    offline_payment_instructions: OFFLINE_PAYMENT_INSTRUCTIONS,
  });
};

const createPhpEvent = async (api: ApiClient, organizerId: number, price: number): Promise<SeededEvent> =>
  createLiveEventWithProduct(api, { organizerId, price, currency: 'PHP' });

const orderShortIdFromUrl = (page: Page): string => {
  const match = page.url().match(/\/checkout\/\d+\/([^/?#]+)\//);
  expect(match, `expected an order short id in ${page.url()}`).not.toBeNull();
  return match![1];
};

interface Buyer {
  firstName: string;
  lastName: string;
  email: string;
}

const reachPaymentStep = async (page: Page, event: SeededEvent, buyer: Buyer): Promise<string> => {
  const checkout = new CheckoutPage(page);
  await checkout.gotoPublicEvent(event.eventId, event.slug);
  await checkout.setFirstProductQuantity(1);
  await checkout.continueToCheckout();
  await checkout.fillOrderDetails(buyer);
  await checkout.fillFirstAttendee(buyer);
  await checkout.continueToPayment();

  return orderShortIdFromUrl(page);
};

const payWithGanap = async (page: Page): Promise<void> => {
  await expect(page.getByTestId('ganap-payment-tab')).toBeVisible();
  await page.getByTestId('ganap-payment-tab').click();
  await page.getByTestId('ganap-payment-button').click();
};

const createGanapPaymentDirect = async (
  request: APIRequestContext,
  eventId: number,
  orderShortId: string,
  sessionId: string,
): Promise<{ status: number; body: { data?: { reference_number?: string; redirect_kind?: string; redirect_value?: string }; message?: string } }> => {
  const response = await request.post(
    `public/events/${eventId}/order/${orderShortId}/ganap/payment?session_identifier=${sessionId}`,
    { headers: { Accept: 'application/json' } },
  );

  return { status: response.status(), body: await response.json().catch(() => ({})) };
};

const ageGanapPayments = (orderShortId: string, minutes: number): void => {
  const shortId = orderShortId.replace(/'/g, "''");
  const sql = [
    'update ganap_payments',
    `set created_at = (now() at time zone 'utc') - interval '${minutes} minutes'`,
    `where order_id = (select id from orders where short_id = '${shortId}')`,
  ].join(' ');

  execFileSync('psql', [DATABASE_URL, '--no-psqlrc', '--set', 'ON_ERROR_STOP=1', '--command', sql], { stdio: 'pipe' });
};

const sendGanapWebhook = async (
  request: APIRequestContext,
  organizerId: number,
  payload: Record<string, unknown>,
  secret: string,
  signature?: string,
): Promise<number> => {
  const rawBody = JSON.stringify(payload);
  const response = await request.post(`public/webhooks/ganap/${organizerId}`, {
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      'X-Ganap-Event': 'transaction.paid',
      'X-Ganap-Signature': signature ?? signatureOf(rawBody, secret),
    },
    data: rawBody,
  });

  return response.status();
};

test.beforeAll(async () => {
  await startStub();
});

test.afterAll(async () => {
  await stopStub();
});

test.describe('Ganap QR Ph', () => {
  test.beforeEach(async () => {
    await startStub();
  });

  test('an organizer saves the Ganap project and the secrets survive a blank re-save', async ({ freshAccount, publicApi }) => {
    const organizerId = freshAccount.organizerId;
    const credentials: GanapCredentials = {
      projectUuid: FRESH_PROJECT_UUID,
      checkoutSecret: FRESH_CHECKOUT_SECRET,
      webhookSecret: FRESH_WEBHOOK_SECRET,
    };
    const page = await freshAccount.newAuthedPage();
    const organizer = new OrganizerPage(page);

    const renderLoops: string[] = [];
    page.on('console', (message) => {
      if (/Maximum update depth exceeded/.test(message.text())) {
        renderLoops.push(message.text());
      }
    });

    await organizer.gotoSettings(organizerId);

    const section = page.locator('#ganap-payments');
    await expect(section.getByText('Not configured')).toBeVisible();

    await section.getByLabel(/^Checkout project UUID/).fill(credentials.projectUuid);
    await section.getByLabel(/^Checkout secret/).fill(credentials.checkoutSecret);
    await section.getByLabel(/^Webhook secret/).fill(credentials.webhookSecret);
    await section.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Ganap settings saved.')).toBeVisible();

    await organizer.gotoSettings(organizerId);

    const saved = page.locator('#ganap-payments');
    await expect(saved.getByText('Connected')).toBeVisible();
    await expect(saved.getByLabel(/^Checkout project UUID/)).toHaveValue(credentials.projectUuid);
    await expect(saved.getByLabel(/^Checkout secret/)).toHaveValue('');
    await expect(saved.getByLabel(/^Webhook secret/)).toHaveValue('');
    await expect(saved.getByLabel(/^Checkout secret/)).toHaveAttribute('placeholder', /saved/);
    await expect(saved.getByLabel(/^Webhook secret/)).toHaveAttribute('placeholder', /saved/);

    const webhookUrl = await saved.getByLabel(/^Webhook URL/).inputValue();
    expect(webhookUrl).toMatch(new RegExp(`/webhooks/ganap/${organizerId}$`));
    expect(renderLoops, 'the Ganap settings form should not re-initialise on every render').toEqual([]);

    await expect(page.locator('body')).not.toContainText(credentials.checkoutSecret);
    await expect(page.locator('body')).not.toContainText(credentials.webhookSecret);

    await saved.getByRole('button', { name: 'Save' }).click();
    await expect(page.getByText('Ganap settings saved.')).toBeVisible();

    const account = await freshAccount.api.getGanapAccount(organizerId);
    expect(account.has_checkout_secret).toBe(true);
    expect(account.has_webhook_secret).toBe(true);

    await registerProject(credentials);
    await setStubMode('qr_payload');
    const event = await createPhpEvent(freshAccount.api, organizerId, 500);
    await enableGanapPayments(freshAccount.api, event.eventId);

    const order = await createReservedOrder(publicApi, event);
    const payment = await createGanapPaymentDirect(publicApi, event.eventId, order.orderShortId, order.sessionId);

    expect(payment.status, JSON.stringify(payment.body)).toBe(200);
    expect(payment.body.data?.redirect_kind).toBe('qr_payload');

    const checkout = await lastCheckout();
    expect(checkout.body.amount).toBe(500);
    expect(checkout.signatureValid).toBe(true);
    expect(checkout.headers?.['x-ganap-signature']).toBe(signatureOf(String(checkout.rawBody), credentials.checkoutSecret));
  });

  test('a buyer pays with a rendered QR Ph code and a signed webhook completes the order', async ({ page, api, account, publicApi }) => {
    await configureGanapAccount(api, account.organizerId);
    const event = await createPhpEvent(api, account.organizerId, 500);
    await enableGanapPayments(api, event.eventId);
    await setStubMode('qr_payload');

    const buyer: Buyer = { firstName: 'Qr', lastName: 'Buyer', email: uniqueEmail('ganapbuyer') };
    const orderShortId = await reachPaymentStep(page, event, buyer);

    await expect(page.getByTestId('ganap-payment-tab')).toContainText('QR Ph');
    await payWithGanap(page);

    await expect(page.getByText('Scan to pay')).toBeVisible();
    const qrCode = page.locator('svg[height="220"][width="220"]');
    await expect(qrCode).toBeVisible();
    expect(await qrCode.locator('path').count()).toBeGreaterThan(0);

    const checkout = await lastCheckout();
    expect(checkout.body.amount).toBe(500);
    expect(checkout.body.projectUuid).toBe(PROJECT_UUID);
    expect(checkout.signatureValid).toBe(true);
    expect(checkout.headers?.['x-ganap-signature']).toBe(signatureOf(String(checkout.rawBody), CHECKOUT_SECRET));
    expect(String(checkout.rawBody)).toContain('"amount":500');

    const referenceNumber = checkout.referenceNumber;
    expect(referenceNumber).toBeTruthy();

    const delivered = await sendGanapWebhook(publicApi, account.organizerId, {
      event: 'transaction.paid',
      referenceNumber,
      amount: 500,
    }, WEBHOOK_SECRET);
    expect(delivered).toBe(200);

    await page.waitForURL(/\/checkout\/\d+\/[^/]+\/summary/, { timeout: 15_000 });
    await expect(page.getByText(`You're going to ${event.title}!`)).toBeVisible();
    await expect(page.getByText('Confirmation sent to')).toBeVisible();

    const order = (await api.listOrders(event.eventId)).find((candidate) => candidate.short_id === orderShortId);
    expect(order?.status).toBe('COMPLETED');
  });

  test('a retry inside the hold reuses the QR and a later retry opens a new checkout', async ({ api, account, publicApi }) => {
    test.skip(!DATABASE_URL, 'Set E2E_DATABASE_URL to the stack database so the spec can age the payment row.');

    await configureGanapAccount(api, account.organizerId);
    const event = await createPhpEvent(api, account.organizerId, 500);
    await enableGanapPayments(api, event.eventId);
    await setStubMode('qr_payload');

    const order = await createReservedOrder(publicApi, event);
    const first = await createGanapPaymentDirect(publicApi, event.eventId, order.orderShortId, order.sessionId);
    expect(first.status, JSON.stringify(first.body)).toBe(200);

    const firstCheckout = await lastCheckout();
    expect(firstCheckout.body.idempotencyKey).toBe(`${order.orderShortId}-1`);
    expect(firstCheckout.referenceNumber).toBe(first.body.data?.reference_number);

    const insideHold = await createGanapPaymentDirect(publicApi, event.eventId, order.orderShortId, order.sessionId);
    expect(insideHold.status, JSON.stringify(insideHold.body)).toBe(200);
    expect(insideHold.body.data?.reference_number).toBe(first.body.data?.reference_number);

    const heldCheckout = await lastCheckout();
    expect(heldCheckout.referenceNumber).toBe(first.body.data?.reference_number);
    expect(heldCheckout.body.idempotencyKey).toBe(`${order.orderShortId}-1`);

    ageGanapPayments(order.orderShortId, 11);

    const afterHold = await createGanapPaymentDirect(publicApi, event.eventId, order.orderShortId, order.sessionId);
    expect(afterHold.status, JSON.stringify(afterHold.body)).toBe(200);
    expect(afterHold.body.data?.reference_number).toBeTruthy();
    expect(afterHold.body.data?.reference_number).not.toBe(first.body.data?.reference_number);

    const retriedCheckout = await lastCheckout();
    expect(retriedCheckout.body.idempotencyKey).toBe(`${order.orderShortId}-2`);
    expect(retriedCheckout.body.externalReference).toBe(order.orderShortId);
    expect(retriedCheckout.body.amount).toBe(500);
    expect(retriedCheckout.signatureValid).toBe(true);
    expect(retriedCheckout.referenceNumber).toBe(afterHold.body.data?.reference_number);
  });

  test('a hosted redirect hands the buyer to the Ganap page', async ({ page, api, account }) => {
    await configureGanapAccount(api, account.organizerId);
    const event = await createPhpEvent(api, account.organizerId, 500);
    await enableGanapPayments(api, event.eventId);
    await setStubMode('url');

    await reachPaymentStep(page, event, { firstName: 'Hosted', lastName: 'Buyer', email: uniqueEmail('ganaphosted') });
    await payWithGanap(page);

    await page.waitForURL(new RegExp(`^http://localhost:${STUB_PORT}/hosted/`), { timeout: 15_000 });
    await expect(page.getByRole('heading', { name: 'Ganap hosted checkout' })).toBeVisible();

    const checkout = await lastCheckout();
    expect(checkout.referenceNumber).toBeTruthy();
    await expect(page.locator('#reference')).toHaveText(String(checkout.referenceNumber));
  });

  test('a QR image redirect renders the Ganap image', async ({ page, api, account }) => {
    await configureGanapAccount(api, account.organizerId);
    const event = await createPhpEvent(api, account.organizerId, 500);
    await enableGanapPayments(api, event.eventId);
    await setStubMode('qr_image');

    await reachPaymentStep(page, event, { firstName: 'Image', lastName: 'Buyer', email: uniqueEmail('ganapimage') });
    await payWithGanap(page);

    await expect(page.getByText('Scan to pay')).toBeVisible();
    const qrImage = page.locator('img[alt="QR Ph code"]');
    await expect(qrImage).toBeVisible();
    expect(await qrImage.getAttribute('src')).toMatch(/^data:image\/png;base64,/);
    await expect(page.getByRole('link', { name: /Open test payment page/ })).toHaveCount(0);
  });

  test('a Ganap test placeholder offers the ganap.net pay link', async ({ page, api, account }) => {
    await configureGanapAccount(api, account.organizerId);
    const event = await createPhpEvent(api, account.organizerId, 500);
    await enableGanapPayments(api, event.eventId);
    await setStubMode('test');

    await reachPaymentStep(page, event, { firstName: 'Test', lastName: 'Buyer', email: uniqueEmail('ganaptest') });
    await payWithGanap(page);

    await expect(page.getByText('Scan to pay')).toBeVisible();
    const checkout = await lastCheckout();
    const payLink = page.getByRole('link', { name: /Open test payment page/ });
    await expect(payLink).toBeVisible();
    await expect(payLink).toHaveAttribute('href', `https://ganap.net/pay/${checkout.referenceNumber}`);
  });

  test('Ganap is not offered below the peso minimum or for a non-peso event', async ({ page, api, account, publicApi }) => {
    await configureGanapAccount(api, account.organizerId);
    await setStubMode('qr_payload');

    const cheap = await createPhpEvent(api, account.organizerId, 150);
    await enableGanapPayments(api, cheap.eventId);

    await reachPaymentStep(page, cheap, { firstName: 'Cheap', lastName: 'Buyer', email: uniqueEmail('ganapcheap') });
    await expect(page.getByTestId('ganap-payment-tab')).toHaveCount(0);
    await expect(page.getByText('QR Ph')).toHaveCount(0);

    const cheapOrder = await createReservedOrder(publicApi, cheap);
    const cheapPayment = await createGanapPaymentDirect(publicApi, cheap.eventId, cheapOrder.orderShortId, cheapOrder.sessionId);
    expect(cheapPayment.status).toBe(422);
    expect(cheapPayment.body.message).toContain(`at least ₱${GANAP_MINIMUM_ORDER_TOTAL}`);

    const usdEvent = await createLiveEventWithProduct(api, { organizerId: account.organizerId, price: 500, currency: 'USD' });
    await enableGanapPayments(api, usdEvent.eventId);

    await reachPaymentStep(page, usdEvent, { firstName: 'Dollar', lastName: 'Buyer', email: uniqueEmail('ganapusd') });
    await expect(page.getByTestId('ganap-payment-tab')).toHaveCount(0);
    await expect(page.getByText('QR Ph')).toHaveCount(0);

    const usdOrder = await createReservedOrder(publicApi, usdEvent);
    const usdPayment = await createGanapPaymentDirect(publicApi, usdEvent.eventId, usdOrder.orderShortId, usdOrder.sessionId);
    expect(usdPayment.status).toBe(422);
    expect(usdPayment.body.message).toContain('only available for orders in Philippine pesos');
  });

  test('a webhook is verified per organizer and settles an order only once', async ({ api, publicApi }) => {
    const organizerA = await api.createOrganizer(uniqueName('E2E Ganap A'));
    const organizerB = await api.createOrganizer(uniqueName('E2E Ganap B'));

    await configureGanapAccount(api, organizerA.id, {
      projectUuid: PROJECT_UUID,
      checkoutSecret: CHECKOUT_SECRET,
      webhookSecret: WEBHOOK_SECRET,
    });
    const credentialsB: GanapCredentials = {
      projectUuid: OTHER_PROJECT_UUID,
      checkoutSecret: OTHER_CHECKOUT_SECRET,
      webhookSecret: OTHER_WEBHOOK_SECRET,
    };
    await configureGanapAccount(api, organizerB.id, credentialsB);

    const event = await createPhpEvent(api, organizerB.id, 500);
    await enableGanapPayments(api, event.eventId);
    await setStubMode('qr_payload');

    const order = await createReservedOrder(publicApi, event);
    const crossBuyerEmail = uniqueEmail('ganapcross');
    await completePublicOrder(publicApi, event.eventId, order.orderShortId, order.sessionId, {
      order: { first_name: 'Cross', last_name: 'Buyer', email: crossBuyerEmail },
      attendees: [{
        product_id: event.productId,
        product_price_id: event.priceId,
        first_name: 'Cross',
        last_name: 'Buyer',
        email: crossBuyerEmail,
      }],
    });

    const payment = await createGanapPaymentDirect(publicApi, event.eventId, order.orderShortId, order.sessionId);
    expect(payment.status, JSON.stringify(payment.body)).toBe(200);

    const checkout = await lastCheckout();
    const payload = { event: 'transaction.paid', referenceNumber: checkout.referenceNumber, amount: 500 };

    const badSignature = await sendGanapWebhook(publicApi, organizerB.id, payload, credentialsB.webhookSecret, 'not-a-signature');
    expect(badSignature).toBe(401);

    const crossOrganizer = await sendGanapWebhook(publicApi, organizerA.id, payload, WEBHOOK_SECRET);
    expect(crossOrganizer).toBe(200);
    const afterCrossOrganizer = await getPublicOrder(publicApi, event.eventId, order.orderShortId, order.sessionId);
    expect(afterCrossOrganizer.status).toBe('RESERVED');

    const delivered = await sendGanapWebhook(publicApi, organizerB.id, payload, credentialsB.webhookSecret);
    expect(delivered).toBe(200);
    const completed = await getPublicOrder(publicApi, event.eventId, order.orderShortId, order.sessionId);
    expect(completed.status).toBe('COMPLETED');

    const attendeesAfterSettlement = (await api.listAttendees(event.eventId)).length;
    const redelivered = await sendGanapWebhook(publicApi, organizerB.id, payload, credentialsB.webhookSecret);
    expect(redelivered).toBe(200);

    expect((await api.listAttendees(event.eventId)).length).toBe(attendeesAfterSettlement);
    const stillCompleted = await getPublicOrder(publicApi, event.eventId, order.orderShortId, order.sessionId);
    expect(stillCompleted.status).toBe('COMPLETED');
  });

  test('an event that only offers Ganap cannot be published without a Ganap account', async ({ freshAccount }) => {
    const event = await createDraftEventWithTicket(freshAccount.api, freshAccount.organizerId, { price: 25 });
    await freshAccount.api.updateEventSettings(event.eventId, { payment_providers: ['GANAP'] });

    const page = await freshAccount.newAuthedPage();
    await page.goto(`/manage/event/${event.eventId}/dashboard`);
    await page.waitForLoadState('networkidle');

    await page.getByTestId('event-status-toggle').click();
    await expect(page.getByText('Ready to go live?')).toBeVisible();
    await expect(page.getByText('Payment method required to publish')).toBeVisible();

    const publish = page.getByTestId('publish-event-confirm-button');
    await expect(publish).toHaveText('Fix issues to publish');
    await expect(publish).toBeDisabled();

    await expect(freshAccount.api.publishEvent(event.eventId)).rejects.toThrow(/no active payment method/i);
  });

  test('the refund modal states a Ganap refund is manual and records it', async ({ authedPage, api, account, publicApi }) => {
    await configureGanapAccount(api, account.organizerId);
    const event = await createPhpEvent(api, account.organizerId, 500);
    await enableGanapPayments(api, event.eventId);
    await setStubMode('qr_payload');

    const buyerEmail = uniqueEmail('ganaprefund');
    const order = await createReservedOrder(publicApi, event);
    await completePublicOrder(publicApi, event.eventId, order.orderShortId, order.sessionId, {
      order: { first_name: 'Refund', last_name: 'Buyer', email: buyerEmail },
      attendees: [{
        product_id: event.productId,
        product_price_id: event.priceId,
        first_name: 'Refund',
        last_name: 'Buyer',
        email: buyerEmail,
      }],
    });

    const payment = await createGanapPaymentDirect(publicApi, event.eventId, order.orderShortId, order.sessionId);
    expect(payment.status, JSON.stringify(payment.body)).toBe(200);

    const checkout = await lastCheckout();
    const delivered = await sendGanapWebhook(publicApi, account.organizerId, {
      event: 'transaction.paid',
      referenceNumber: checkout.referenceNumber,
      amount: 500,
    }, WEBHOOK_SECRET);
    expect(delivered).toBe(200);
    expect((await getPublicOrder(publicApi, event.eventId, order.orderShortId, order.sessionId)).status).toBe('COMPLETED');

    const orders = new OrderPage(authedPage);
    await orders.goto(event.eventId);
    await orders.chooseRowAction(buyerEmail, 'Refund order');

    await expect(authedPage.getByRole('heading', { name: /^Refund Order/ }).first()).toBeVisible();
    await expect(authedPage.getByText('Ganap has no refund API', { exact: false })).toBeVisible();

    await authedPage.getByRole('button', { name: 'Record Ganap Refund' }).click();

    await expect(authedPage.getByText('Ganap refund recorded successfully.')).toBeVisible();
    await expect(orders.rowByEmail(buyerEmail).getByText(/Refunded/)).toBeVisible();
  });
});
