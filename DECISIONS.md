# Design decisions

The choices behind Pixelforge Studio, why they were made, and what I'd change with more time.

## 1. Money: units and rounding

- **Every amount is an integer number of nanodollars** (1 USD = 1,000,000,000). Postgres stores them as `bigint`; PHP handles them as `int`. Pixelforge's rates and costs have at most 9 decimal places, so nanodollars represent every amount exactly. Floats are never used for money.
- **Parsing:** Pixelforge's decimal strings (`"12.50"`, `"0.046125000"`) are parsed with `brick/math` using `RoundingMode::Unnecessary`. A value with a 10th decimal place throws instead of being rounded.
- **Provider cost** = Σ tokens × rate ÷ 1,000,000, per token type:
    - It uses the `rates` that come back on the generation object, not the live price list, so a price change between submitting and finishing can't change the bill.
    - The result must be a whole number of nanodollars. Otherwise the calculation throws, the webhook returns 500 and Pixelforge retries. We would rather fail loudly than record a wrong amount.
- **Charge** = `ceil(cost × (10000 + markup_bps) / 10000)`, computed in integer arithmetic. The markup is 2,500 basis points (25%), configurable via `PIXELFORGE_MARKUP_BPS`. This ceiling is the only rounding applied to any amount we actually charge: less than one nanodollar per generation, always in our favour.
- **Failed generations** cost and charge 0. Pixelforge doesn't bill them either.
- **Display:**
    - People see 4 decimals (`$0.0461`); the exact 9-decimal value is shown in a tooltip.
    - Display rounding is chosen per use so the UI never overstates what you have or understates what you may pay:
        - an estimate's lower bound rounds down and its upper bound rounds up;
        - a balance rounds down;
        - an amount on hold rounds up.
    - The admin report shows all 9 decimals.
    - The browser never does money arithmetic. The server sends display strings, plus booleans such as `affordable`.

## 2. The estimate range

The estimate is computed on the server from the live `/v1/pricing` response (cached for 10 minutes, with a last-good copy kept in case Pixelforge is down). The same code produces the stored estimate, so the page and the database can't disagree.

| Part               | Minimum                                                 | Maximum                                                |
| ------------------ | ------------------------------------------------------- | ------------------------------------------------------ |
| Prompt text tokens | `floor(ceil(chars / chars_per_token) × (1 − variance))` | `ceil(ceil(chars / chars_per_token) × (1 + variance))` |
| Reference images   | exactly 765 tokens each                                 | same                                                   |
| Output tokens      | exact for size × quality                                | same                                                   |
| Reasoning tokens   | bottom of the documented range                          | top of the range                                       |

- Characters are counted as Unicode code points (`mb_strlen`), so an emoji counts once.
- The provider-cost minimum rounds down and the maximum rounds up. Both get the markup ceiling.
- Every succeeded generation in testing was charged inside its estimate (see the README).

## 3. State machine and terminal rules

`pending → queued → processing → succeeded | failed`

- **pending:** saved locally and not yet accepted by Pixelforge. Saving first means a request survives a queue or Pixelforge outage.
- **One writer:** a single class (`GenerationStateMachine`) changes status. Every source of news goes through `apply()` with Pixelforge's generation object: the POST response, webhooks, polling and the "Refresh status" button.
- **Rules:**
    - Status only moves forward.
    - `succeeded` and `failed` are final.
    - A stale or repeated update is ignored.
- **Locking:** each update runs in a transaction with the generation row locked (`SELECT … FOR UPDATE`). Cost and credits are recorded once, on the transition into a final state, so two racing webhooks can't both record a charge.
- **Failure reasons:**
    - `provider_failed`: Pixelforge failed it.
    - `rejected`: a 4xx at submission, such as a content policy rejection or the daily limit.
    - `gave_up`: our own retry caps ran out.

    Every failure message shown to users says they were not charged.

## 4. Idempotency and early webhooks

- **Unique idempotency key:** each generation has an `idempotency_key` (UUID) that is sent as `Idempotency-Key` on every submit attempt. A retry after a timeout or a lost response replays the same generation instead of creating a second one.
- **Separate public id:** the public id (`uuid`) is separate from the idempotency key and from Pixelforge's id. The browser never sees our internal ids, idempotency keys or Pixelforge ids.
- **Early webhooks:** a webhook can arrive before our POST has returned, so we don't know Pixelforge's id yet. Every generation is created with `metadata.app_generation_id`, and the webhook handler matches events by Pixelforge id or, failing that, by that metadata.
- **Late POST response:** if the POST response arrives after the webhook, it is just an older status and is ignored.
- **Single-dispatch submit job:** the submit job is unique per generation for 25 minutes. That is longer than its own retry window, and short enough that a crashed worker can't block the reconcile job from re-sending it.

## 5. Webhook verification and dedupe

- **Signature check:**
    - The signature is HMAC-SHA256 over `timestamp.raw_body`, compared with `hash_equals`.
    - It must be within ±300 seconds, and several `v1` signatures are accepted to allow secret rotation.
    - A bad signature gets 400.
    - A missing secret gets 500, so Pixelforge keeps retrying until it is configured.
- **Dedupe by event id:**
    - `webhook_events.event_id` is unique, and the event row is inserted with `INSERT … ON CONFLICT DO NOTHING`.
    - Zero rows inserted means a duplicate, which is acknowledged with 200 and not processed again.
    - We use `ON CONFLICT` rather than catching the unique violation because, in Postgres, a failed statement aborts the surrounding transaction.
- **Inline processing:**
    - Webhooks are processed inline, not queued. Recording the event and applying it happen in one transaction.
    - A 200 means the change is committed. If anything throws, the event row is rolled back too, so Pixelforge's retry is processed rather than skipped as a duplicate.
- **Unknown generations:** events for generations we don't recognise are stored, logged and acknowledged.
- **Route placement:** the webhook route sits outside the `web` middleware group, so there is no session, cookie or CSRF token per call.

## 6. Retries and backoff caps

Submission is a queued job. Its retry state lives on the row (`submit_attempts`, `server_error_attempts`), where it can be seen and queried.

| Pixelforge answer                           | What we do                                                                                                                                       | Cap                                                 |
| ------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------ | --------------------------------------------------- |
| 429 concurrency / rate limit                | Release with backoff 5 s, doubling to 60 s, never below `Retry-After`, plus 0–20% jitter. The card says "Waiting for a free slot at Pixelforge…" | Give up 15 minutes after the generation was created |
| 5xx (incl. `[overloaded]`) or timeout       | Backoff 2 s, doubling to 60 s, plus jitter. The card says "Pixelforge is busy, retrying…"                                                        | 6 attempts, then `gave_up` (free)                   |
| Other 4xx (policy, validation, daily limit) | Fail at once as `rejected` (free). 401/404/409 are logged as critical, since they mean a configuration problem                                   | none                                                |

The longest single delay (72 s with jitter) stays under the 2-minute threshold the polling fallback uses, so a generation waiting between retries is never mistaken for a stuck one.

## 7. Polling fallback (reconcile)

`pixelforge:reconcile` runs every minute through the scheduler and handles generations that have been in flight with no update for 2 minutes:

- **pending:** the submit job was lost, so it is dispatched again. The idempotency key makes this safe.
- **queued or processing:** no webhook has come, so we `GET /v1/generations/{id}` and apply the result.

It makes at most 20 Pixelforge calls per run, oldest first, staying inside the 60 requests/minute shared by all keys. Polled rows are touched so the cap rotates fairly, and a 429 ends the run.

Users also have a throttled "Refresh status" button on in-flight cards.

The History page polls our own server every 2.5 s (an Inertia partial reload of just the list and the balance), and only while something is in flight.

## 8. Image expiry

- Pixelforge's signed image URLs last 24 hours. We store the URL and `image_url_expires_at`.
- After expiry the server stops sending the URL, and the card shows "Image expired".
- The browser also re-checks every 30 s and on an `<img>` load error, so a page left open goes from the image to "Image expired" without a reload.
- Images are not copied anywhere (see "Next").

## 9. Admin report and reconciliation

- **Access:** `/admin/report`, behind a Gate that checks the user's email against `ADMIN_EMAILS` (case-insensitive). It is also throttled, because each view calls Pixelforge's usage endpoint.
- **What it shows:**
    - Rows are grouped by **UTC completion day**, then by user: succeeded generations, credit spend (Σ `charge_nano`), provider cost (Σ `provider_cost_nano`) and profit.
    - It adds day subtotals and a grand total, with 9-decimal amounts summed as `bigint` in SQL.
- **Why completion day:** that is how Pixelforge bills. `completed_at` is Pixelforge's own timestamp, not the time our webhook arrived, so a generation finishing at 23:59:59 UTC lands on the same day on both sides.
- **Date range:** the default is the last 7 UTC days, with a maximum of 92 (Pixelforge's limit). An invalid range shows the default with the reason rather than an error page.
- **Reconciliation panel:**
    - It calls `GET /v1/usage` for the same range with this environment's API key, parses `cost_usd` exactly, and compares it with our provider cost for every day, including zero days.
    - ✓ means equal to the nanodollar; ✗ shows the difference (ours − Pixelforge's).
    - It is a deferred prop, so our numbers render immediately.
    - If Pixelforge errors, a message appears instead of a broken page.
- **What a ✗ would mean:** a generation we gave up on after timeouts that Pixelforge still completed and billed, or a lost webhook the reconcile job hasn't picked up yet.

## 10. Balance holds

Credits are an **append-only ledger** (`credit_transactions`), and the balance is the sum of a user's rows.

| Type           | Amount          | When                                     |
| -------------- | --------------- | ---------------------------------------- |
| `purchase`     | + $1 / $5 / $20 | fake "Buy credits"                       |
| `hold`         | − estimate max  | on submit                                |
| `hold_release` | + estimate max  | when the generation finishes, either way |
| `charge`       | − exact charge  | on success only                          |

- **No overspend:**
    - On submit, one transaction locks the user row, checks that balance ≥ the estimate's maximum, creates the generation and writes the hold.
    - Two simultaneous submits from one user queue on that lock, so the second sees the first's hold.
- **Settlement:**
    - Settlement happens in the state machine's transaction: success releases the hold and charges the exact amount; any failure only releases.
    - A unique `(generation_id, type)` index makes a second release or charge impossible.
    - Release and charge are written only if a hold exists, so generations created before credits existed never get ledger rows.
- **Double clicks:** each purchase carries a browser-generated idempotency key (unique in the database), so a double click buys once. The buttons are also disabled while a purchase is in flight.
- **Charge above the hold:** if the charge were ever above the hold (it can't be with exact pricing, because the maximum uses the top of every range), we charge the real amount anyway, since that is what Pixelforge billed, and log a warning.
- **Blocking:**
    - A zero balance shows "Buy credits to start".
    - A balance below the estimate's maximum shows "Not enough credits" with the buy buttons.
    - The server check stays the authority, for example when two tabs are open.

## 11. Rate limits

Each throttled action has its own per-user limit:

| Action         | Limit per user |
| -------------- | -------------- |
| live estimate  | 60/min         |
| generate       | 10/min         |
| refresh status | 10/min         |
| buy credits    | 10/min         |
| admin report   | 20/min         |

A bare `throttle:N,1` keys its counter by user only, so every throttled route would share one counter. Typing a prompt (dozens of estimate calls) would then use up the submits.

When an Inertia form post is rate limited (429) or its session has expired (419), the user goes back to the form with a toast that says what happened, rather than nothing. JSON calls and page loads keep a plain 429.

## 12. Hosting

- **Self-hosted:** the app runs on any host with PHP 8.4, PostgreSQL, a queue worker and cron. There are no managed-platform dependencies; Postgres backs the queue, cache and sessions.
- **No proxies trusted by default:** with Nginx or Caddy handing requests straight to PHP-FPM, the client address is already the visitor's, and HTTPS is detected without forwarded headers. Trusting proxies that aren't there would let anyone fake their IP and slip past IP-based limits such as the login throttle. Behind a load balancer or CDN, `TRUSTED_PROXIES` lists it.
- **URL scheme:** generated URLs follow `APP_URL`'s scheme.
- **No redirects on the webhook:** nothing in the app redirects `/webhooks/pixelforge`, and a test confirms this even with HTTPS forced. That matters because Pixelforge doesn't follow redirects.

## 13. Verified end to end

A full run against the real Pixelforge API with the local key was driven through the UI in a headless browser:

- every generation status;
- each test keyword;
- reference images;
- five concurrent submits;
- double-click purchases;
- over-spend blocking;
- the admin report.

Results:

- **Reconciliation:** our provider cost for the day, **$2.376787500 across 29 generations**, matched Pixelforge's `GET /v1/usage` exactly (✓).
- **Webhooks:** 17 deliveries, 14 processed and 3 duplicates ignored, all answered 200. The `[duplicate]` generation was charged once.
- **Charges:** every succeeded generation was charged inside its estimate, and every failure was free.
- **Fixed as a result:** the shared throttle counter (see Rate limits), a server/browser render mismatch in relative timestamps, and two inaccurate messages.

**Known issue:** once, the Generate button stayed disabled for more than 30 s, and it couldn't be reproduced.

## 14. Trade-offs

- **Polling instead of websockets:** polling every 2.5 s while something is in flight is simple and needs no extra infrastructure. It costs a few cheap requests per open History tab.
- **Inline webhook processing:** this gives a clear meaning to the 200 and is fast at this scale. At high volume I'd store the event and process it on a queue.
- **Balance is a sum:** there is nothing to drift, and one indexed sum per request is cheap at this size.
- **Database queue and cache:** one less service to run. Redis would be the step up.
- **Giving up after timeouts:** the user is told they weren't charged and isn't, even if Pixelforge later completes the generation. We absorb that cost, and the reconciliation panel makes it visible.
- **Fake purchases:** there is no payment provider. The ledger is ready for one: a real purchase would be a `purchase` row written by a payment webhook, with the same idempotency approach.
- **No password reset or email verification:** the app sends no mail, and registration plus login is enough for the exercise.

## 15. What I'd do next with more time

1. Copy finished images to our own storage (S3), so history doesn't expire after 24 hours.
2. Push status updates over websockets (Reverb), and keep polling as the fallback.
3. Automatically retry Pixelforge `internal_error` failures once, with a new idempotency key, under the same hold.
4. Add a per-user daily spend cap, and refunds as a ledger `refund` type.
5. Write a scheduled reconciliation that alerts on any ✗ day, instead of waiting for someone to open the report.
6. Queue webhook processing, and keep a cached balance column updated in the same transaction once volume needs it.
7. Add a real payment provider for purchases, an audit view of the ledger for admins, and CSV export of the report.
