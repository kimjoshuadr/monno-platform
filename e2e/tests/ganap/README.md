# Ganap QR Ph (Playwright)

End-to-end checks for the Ganap QR Ph payment provider: organizer credentials,
the four checkout states Ganap can hand back, signed webhook settlement, the
peso/currency gate, the publish gate and the manual refund.

## Running

The spec drives a real stack, so the backend's `GANAP_BASE_URL` must point at
the stub in this folder. The spec starts the stub itself (port `GANAP_STUB_PORT`,
default `8099`) and reuses one that is already listening:

```bash
cd e2e
E2E_BASE_URL=http://localhost:5690 E2E_API_URL=http://127.0.0.1:8090/ \
E2E_DATABASE_URL=postgres://127.0.0.1:5432/monno_ganap_e2e \
  npx playwright test tests/ganap --workers=1 --project=chromium
```

`E2E_DATABASE_URL` is the stack's database, used only by the retry test: it ages
a `ganap_payments` row past Ganap's ten-minute hold so the retry path runs
without waiting. That test skips when the variable is unset.

`E2E_API_URL` is the API root. It needs no `/api` suffix when the API is served
directly by `php artisan serve`; the docker stacks publish the API under `/api`.

The webhook delivery is made by the spec, not the stub: it signs the exact body
with the organizer's webhook secret and posts it to
`public/webhooks/ganap/{organizerId}`.

## Not here

Signature verification, amount mismatches, organizer binding and the
double-delivery path are also covered by backend tests
(`backend/tests/**/Ganap*`); this folder proves them through the HTTP surface a
gateway actually uses.
