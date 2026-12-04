import {GanapRedirectKind, Order} from "../types.ts";

export const GANAP_CURRENCY = 'PHP';

/** Ganap's own floor for a single QR Ph checkout, in pesos. */
export const GANAP_MINIMUM_ORDER_TOTAL = 200;

/** The QR Ph hold Ganap grants before the payload stops being payable. */
export const GANAP_PAYMENT_WINDOW_MS = 10 * 60 * 1000;

export const GANAP_POLL_INTERVAL_MS = 3000;

export const GANAP_DOCS_URL = 'https://ganap.net/docs/';

export const canUseGanap = (
    order?: Pick<Order, 'currency' | 'total_gross'> | null,
): boolean => !!order
    && order.currency === GANAP_CURRENCY
    && order.total_gross >= GANAP_MINIMUM_ORDER_TOTAL;

export const isGanapQrKind = (kind: GanapRedirectKind): boolean => kind !== 'url';
