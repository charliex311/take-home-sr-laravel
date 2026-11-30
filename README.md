# Pixelforge Studio

Pixelforge Studio lets signed-in users generate images through **Pixelforge**, a simulated AI image API, and pay exactly what Pixelforge charges plus a 25% markup, down to the nanodollar.

**Live demo:** the URL is included with the submission.

## What it does

- **Generate**:
    - Write a prompt, pick a size and quality, and optionally add up to 4 reference image URLs.
    - A **live price range** updates as you type and opens into a breakdown of text, reference images, output, reasoning and markup.
    - Submitting **holds** the top of that range from your credit balance.
- **History**:
    - Every generation appears with its status, live, without reloading: Queued → Processing → Done or Failed.
    - Each card shows the estimate, the **exact charge** once finished (hover for all 9 decimals), and the image.
    - Failed generations are free and say why in plain language.
    - Images expire 24 hours after completion, and the card then says so.
- **Credits**:
    - A balance in the header, and fake purchases of $1, $5 or $20 (nothing is paid).
    - A ledger page with a running balance.
    - When a generation finishes, its hold is released and the exact cost is charged; a failure only releases the hold.
    - You can't submit more than your balance can cover.
- **Admin report** at `/admin/report`, for emails listed in `ADMIN_EMAILS`:
    - Per UTC completion day and per user: succeeded generations, credit spend, provider cost and profit, with day subtotals and a grand total.
    - A **reconciliation panel** compares our provider cost per day with Pixelforge's `GET /v1/usage` for the same key: ✓ when equal to the nanodollar, ✗ with the difference otherwise.

**Behind the scenes:**

- Webhooks are verified with HMAC, deduplicated by event id, and safe to receive out of order or before our own request has returned.
- Submissions retry safely with an idempotency key and capped backoff.
- A scheduled job polls Pixelforge for anything a webhook didn't settle.

The reasoning behind each of these is in [DECISIONS.md](DECISIONS.md).

## Stack

- Laravel 13 on PHP 8.4, Inertia 3 with Vue 3 and TypeScript, and Tailwind.
- PostgreSQL 16, which also backs the queue, cache and sessions.
- `brick/math` for exact decimal parsing and integer money.
- PHPUnit, Larastan (level 7), Pint and ESLint/Prettier with vue-tsc.

## Local setup

**Requirements:**

- PHP 8.4 with `pdo_pgsql` and `bcmath`;
- Composer;
- Node 22;
- PostgreSQL 16;
- a tunnel such as [ngrok](https://ngrok.com), so Pixelforge can reach your webhook.

**Steps:**

1. Create the databases:

    ```bash
    createdb take_home
    createdb take_home_testing
    ```

2. Install, create `.env`, generate the app key, migrate and build:

    ```bash
    composer setup
    ```

    Then edit `.env`: database credentials (for peer auth over the socket, use `DB_HOST=/var/run/postgresql`), plus the Pixelforge values below.

3. **Use two Pixelforge API keys**, one for local development and one for production.
    - Each key has its own webhook URL and signing secret.
    - Pixelforge's usage report is per key, so keeping them apart keeps the admin reconciliation exact.
    - The rate limits (60/min, 3 concurrent, 500/day) are shared by all keys on the account.
4. Start everything (web server, queue worker, scheduler, log tail and Vite):

    ```bash
    composer run dev
    ```

5. Start a tunnel with `ngrok http 8000`. Set `https://<tunnel>/webhooks/pixelforge` as the **local** key's webhook URL in the Pixelforge dashboard, and press **Send test event**: it should show 200.
6. Open http://localhost:8000 and register. To create the reviewer and admin accounts instead:

    ```bash
    php artisan app:reviewer-accounts
    ```

    This creates `reviewer@example.com` and the first `ADMIN_EMAILS` address, each with a random password that is printed once and stored only as a hash.
    - Running it again changes nothing.
    - `--reset-passwords` issues new passwords.

## Environment variables

| Variable                                                                           | Purpose                                                                                                                                                       |
| ---------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `APP_URL`                                                                          | Base URL (`http://localhost:8000` locally)                                                                                                                    |
| `DB_CONNECTION`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | PostgreSQL                                                                                                                                                    |
| `QUEUE_CONNECTION=database`, `CACHE_STORE=database`, `SESSION_DRIVER=database`     | All backed by Postgres                                                                                                                                        |
| `PIXELFORGE_BASE_URL`                                                              | `https://pixelforge.promptedit.dev/v1`                                                                                                                        |
| `PIXELFORGE_API_KEY`                                                               | This environment's API key                                                                                                                                    |
| `PIXELFORGE_WEBHOOK_SECRET`                                                        | That key's webhook signing secret                                                                                                                             |
| `PIXELFORGE_MARKUP_BPS`                                                            | Markup in basis points (default `2500` = 25%)                                                                                                                 |
| `ADMIN_EMAILS`                                                                     | Comma-separated emails allowed to see `/admin/report`                                                                                                         |
| `TRUSTED_PROXIES`                                                                  | Empty when Nginx/Caddy passes requests straight to PHP-FPM (the usual self-hosted setup). Behind a load balancer or CDN: `*` or its comma-separated addresses |
| `LOG_STACK`                                                                        | `single` locally; `daily` in production, so logs rotate                                                                                                       |

`.env.example` lists them all with placeholders.

## Deploying

The app is self-hosted, and runs on any Linux server that has:

- **PHP 8.4** (FPM) with `pgsql`, `bcmath`, `intl`, `mbstring`, `xml`, `curl` and `zip`;
- **PostgreSQL 16**;
- **Nginx or Caddy**;
- **Node 22** and **Composer**, to build;
- **Supervisor** (or systemd) for the queue worker;
- **cron** for the scheduler.

1. **Configure** `.env` from `.env.example`:
    - `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://<your-domain>`, then `php artisan key:generate`;
    - the database credentials;
    - the **production** Pixelforge key and its webhook signing secret;
    - `ADMIN_EMAILS`;
    - `LOG_STACK=daily`, `SESSION_SECURE_COOKIE=true`;
    - leave `TRUSTED_PROXIES` empty unless a load balancer or CDN sits in front.
2. **Build:**

    ```bash
    composer install --no-dev --optimize-autoloader
    npm ci
    npm run build
    ```

3. **Migrate and cache:**

    ```bash
    php artisan migrate --force
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    ```

4. **Queue worker**, kept running by Supervisor or systemd:

    ```
    php artisan queue:work database --sleep=1 --timeout=60 --max-time=3600
    ```

    After each deploy, run `php artisan queue:restart` so workers load the new code.

5. **Scheduler** (it runs `pixelforge:reconcile` every minute):

    ```
    * * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
    ```

6. **HTTPS:**
    - Point the web root at `public/` and serve the site over HTTPS (Let's Encrypt).
    - Redirect `http://` → `https://` at the web server if you like, but set the webhook URL to the exact final `https://` address. Pixelforge does not follow redirects of any kind.
7. **Webhook:** set `https://<your-domain>/webhooks/pixelforge` as the **production** key's webhook URL. **Send test event** must show 200:
    - **400** means the signing secret doesn't match;
    - **500** means it isn't set;
    - **3xx** means the URL isn't the final one.
8. **Accounts:**

    ```bash
    php artisan app:reviewer-accounts
    ```

    This prints the reviewer's and admin's passwords once.

## Tests

```bash
composer test        # Pint check, type check, then PHPUnit
composer ci:check    # ESLint/Prettier, vue-tsc and the full test run, as CI does
```

- Tests run on PostgreSQL (`take_home_testing`) and **never call Pixelforge**: every HTTP call is faked, and stray requests fail the test.
- `phpunit.xml` forces fake Pixelforge settings, so no secret is needed. CI (GitHub Actions) runs the same checks against a Postgres service.

**Coverage:**

- **Money:** the documented worked maximum, the markup ceiling, failed generations costing nothing, and rates taken from the generation rather than live pricing.
- **Estimates:** a pricing fixture and Unicode prompts.
- **Signature verification.**
- **Webhooks:** duplicates, out-of-order events, early events matched by metadata, and failures.
- **Submit job:** 429, 503, 400, idempotent replay and the retry cap.
- **Reconcile.**
- **Admin report:** sums and the usage comparison.
- **Credits:** blocking, the hold/release/charge ledger, and no double charge on duplicate events.

## Manual test script

Use these keywords anywhere in a prompt:

| Keyword        | Expected                                                                                           |
| -------------- | -------------------------------------------------------------------------------------------------- |
| `[succeed]`    | Always succeeds. Try low, medium and high: each is charged inside its estimate                     |
| `[fail]`       | Accepted, then fails while processing. **Free**, with a plain-language reason                      |
| `[slow]`       | Takes 60–90 s; the History card moves from Processing to Done without a reload                     |
| `[duplicate]`  | Every webhook is delivered twice; **charged once**                                                 |
| `[overloaded]` | Every submit gets 503. Shows "Pixelforge is busy, retrying…", then gives up after 6 attempts. Free |
| `[blocked]`    | Rejected at submission (content policy). Free                                                      |

Also try:

- A prompt with 2 reference image URLs: the breakdown shows the reference-image tokens.
- Five quick submits: some wait for a free slot, since Pixelforge allows 3 at a time, and all finish.
- **Buy credits** with a double click: credits are added once.
- A balance below an estimate's maximum: "Not enough credits".
- The admin report for today: every day shows ✓ against Pixelforge.

### Results of a full local run

Run on 2026-11-30 against the real Pixelforge API with the local key. The browser was driven entirely through the UI.

| Check                           | Result                                                                                                                                                                      |
| ------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `[succeed]` low / medium / high | Charged $0.0199 / $0.0773 / $0.3127, each inside its estimate ($0.0140–$0.0219, $0.0581–$0.0864, $0.2306–$0.3401). Each charge equals `ceil(cost × 1.25)` to the nanodollar |
| 2 reference images              | The breakdown listed the reference images; charged $0.1043 within $0.0772–$0.1055                                                                                           |
| `[fail]`                        | Failed after 15 s, free. The ledger shows only hold and release                                                                                                             |
| `[slow]`                        | Processing → Done after 93 s, without a reload                                                                                                                              |
| `[duplicate]`                   | Each event was delivered twice and both copies got 200. Each was stored once, and there was one charge                                                                      |
| `[overloaded]`                  | "Pixelforge is busy, retrying…", then failed and free after 6 attempts (78 s)                                                                                               |
| `[blocked]`                     | Rejected in 3 s, free                                                                                                                                                       |
| Five quick submits              | Some showed "Waiting for a free slot at Pixelforge…", and all 5 finished                                                                                                    |
| Double-click "Buy $5"           | Added $5 once                                                                                                                                                               |
| Over-spend                      | With $0.1048 left and up to $0.4476 needed: "Not enough credits", submit disabled                                                                                           |
| Webhook dedupe                  | 17 deliveries → 14 events processed, 3 duplicates ignored                                                                                                                   |
| Admin reconciliation (today)    | **✓**: ours $2.376787500 for 29 generations = Pixelforge `/v1/usage` $2.376787500 for 29 generations                                                                        |
| Logs                            | No errors or warnings in `laravel.log`, and no failed jobs                                                                                                                  |

## Known limits

- **Timeouts at submission:**
    - If every submit attempt times out, we stop and the generation is shown as failed and free.
    - Pixelforge may in fact have accepted one of those requests and completed it. The user is still not charged, the admin reconciliation would show the difference as ✗, and a warning is logged.
- **Image expiry:** images are Pixelforge's signed URLs, which stop working after 24 hours. They are not copied to our own storage.
- **Polling:** status updates come from polling our own server every 2.5 s while something is in flight, not from websockets.
- **Fake purchases:** there is no payment provider.
- **Account features:** there is no password reset or email verification, since the app sends no email.
- **Inline webhooks:** webhooks are processed inline. At high volume they'd move onto a queue.
- **Admin report range:** at most 92 days at a time, which is Pixelforge's limit for `/v1/usage`.
