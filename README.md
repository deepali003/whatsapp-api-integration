# WhatsApp Business Cloud API Integration (Laravel 12)

## 1. Project Overview

This repository provides a production-structured **Laravel 12** backend integrating directly with **Meta's official WhatsApp Business Platform (Cloud API)** over Graph API `v26.0`. It supports sending free-form text messages (within the 24-hour customer-service window), sending approved template messages (such as `hello_world`), verifying Meta webhooks, validating `X-Hub-Signature-256` HMAC SHA-256 signatures, persisting incoming messages idempotently, and tracking asynchronous delivery statuses (`accepted` -> `sent` -> `delivered` -> `read` / `failed`).

> **Scope Distinction:**
> - **Implemented in Application Code:** `WhatsAppService`, API controllers, Form Request validation, HMAC SHA-256 webhook signature middleware, Bearer/`X-API-Key` endpoint protection, rate limiting, MySQL migrations, models, error mapping, logging, Bruno collection, and automated feature tests.
> - **Manual Setup in Meta Developer Dashboard:** Creating a Meta App, adding the WhatsApp product, generating an access token, adding and verifying a test recipient phone number, and registering your ngrok HTTPS webhook URL and `messages` webhook subscription.

---

## 2. Technologies Used

- **Backend Framework:** Laravel 12 (`laravel/framework:^12.0`)
- **Language:** PHP 8.2+
- **Database:** MySQL / MariaDB
- **External API:** Meta Official WhatsApp Cloud API (`https://graph.facebook.com/v26.0`)
- **HTTP Client:** Laravel HTTP Client (`Illuminate\Support\Facades\Http`)
- **Version Control:** Git

---

## 3. Open-Source Tools Used

- **Bruno:** Open-source API client (`bruno/WhatsApp-Cloud-API/`) for executing and demonstrating API requests without committing secrets.
- **ngrok:** Secure HTTPS tunneling tool for exposing the local Laravel server so Meta's webhook servers can reach `GET/POST /api/whatsapp/webhook`.
- **PHPUnit:** Automated local test verification (`tests/Feature/WhatsAppIntegrationTest.php`).

---

## 4. Prerequisites

- PHP `>= 8.2` with `curl`, `openssl`, `pdo_mysql`, `mbstring`, `zip`, and `fileinfo` extensions enabled
- Composer `>= 2.x`
- MySQL / MariaDB (e.g., via XAMPP)
- Git
- [Bruno](https://www.usebruno.com/) installed
- [ngrok](https://ngrok.com/) installed and authenticated
- A Meta Developer account and personal WhatsApp-enabled phone for live testing

---

## 5. Laravel Installation Instructions

```bash
git clone <your-repo-url> whatsapp-api-assignment
cd whatsapp-api-assignment
composer install
cp .env.example .env
php artisan key:generate
```

*(If starting from this workspace directly, `.env` and dependencies are already initialized; run `composer install` only if `vendor/` is missing.)*

---

## 6. Database Configuration

1. Start **MySQL** (for example, click **Start** next to MySQL in the XAMPP Control Panel).
2. Create the database:
   ```sql
   CREATE DATABASE whatsapp_api_assignment CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```
3. Configure `.env`:
   ```env
   DB_CONNECTION=mysql
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=whatsapp_api_assignment
   DB_USERNAME=root
   DB_PASSWORD=
   ```
4. Run migrations:
   ```bash
   php artisan migrate
   ```

This creates:
- `whatsapp_messages` — stores outgoing/incoming messages, unique Meta `message_id` (`wamid`), direction, status, `status_updated_at`, `error_details`, and `raw_payload`.
- `whatsapp_webhook_events` — stores deduplicated webhook payloads (`event_hash` unique index) for auditing and debugging.

---

## 7. Meta Developer Account Creation Instructions *(Manual)*

1. Visit [developers.facebook.com](https://developers.facebook.com/) and sign in with a Facebook/Meta account.
2. Click **My Apps** -> **Create App** (or follow onboarding to register as a Meta Developer).
3. Link or create a Meta Business Portfolio when prompted.

---

## 8. Meta Application Setup *(Manual)*

1. In **My Apps**, click **Create App**.
2. Choose **Other** -> **Business** app type (or select the **WhatsApp** / **Connect with customers through WhatsApp** use case).
3. Enter an app name (e.g., `Laravel WhatsApp Cloud Assignment`) and your contact email, then click **Create App**.

---

## 9. WhatsApp Product Configuration *(Manual)*

1. In your App Dashboard, locate **Add products to your app**.
2. Find **WhatsApp** and click **Set up**.
3. Select or create a **Meta Business Account** when prompted.

---

## 10. WABA and Test Phone Number Configuration *(Manual)*

1. Go to **WhatsApp** -> **API Setup** in the left sidebar.
2. Meta provides a **Test phone number** (in the "From" dropdown) for development.
3. In the **To** field, click **Manage phone number list** -> **Add phone number**.
4. Enter your personal WhatsApp phone number in international format and verify it with the OTP sent to your WhatsApp app.
   - *Important:* In Sandbox/Test mode, Meta only delivers messages to verified numbers in this list (otherwise Meta returns error `131030`).

---

## 11. Where to Obtain Phone Number ID, WABA ID, Access Token, and App Secret *(Manual)*

| Variable | Where to Find It in Meta Developer Dashboard |
| --- | --- |
| `WHATSAPP_TOKEN` | **WhatsApp -> API Setup -> Temporary access token** (24h). For production/longer testing, create a **System User** in Meta Business Settings with `whatsapp_business_messaging` and `whatsapp_business_management` permissions. |
| `WHATSAPP_PHONE_NUMBER_ID` | **WhatsApp -> API Setup -> Phone number ID** (under the "From" test number). |
| `WHATSAPP_BUSINESS_ACCOUNT_ID` | **WhatsApp -> API Setup -> WhatsApp Business Account ID** (right next to Phone number ID). |
| `WHATSAPP_APP_SECRET` | **App Settings -> Basic -> App Secret** (click **Show**). Required for `X-Hub-Signature-256` verification. |
| `WHATSAPP_VERIFY_TOKEN` | A strong random string **you choose** (must match the Verify Token entered in Meta Webhooks). |

---

## 12. Environment Variable Configuration

Update `.env` (never commit `.env` to Git):

```env
WHATSAPP_TOKEN=your_meta_access_token
WHATSAPP_PHONE_NUMBER_ID=your_phone_number_id
WHATSAPP_BUSINESS_ACCOUNT_ID=your_waba_id
WHATSAPP_VERIFY_TOKEN=your_chosen_webhook_verify_token
WHATSAPP_APP_SECRET=your_meta_app_secret
WHATSAPP_API_VERSION=v26.0
WHATSAPP_API_BASE_URL=https://graph.facebook.com
WHATSAPP_API_TIMEOUT=15

# Local API access token for calling /api/whatsapp/send, send-template, and messages
WHATSAPP_API_ACCESS_TOKEN=generate_a_strong_random_local_token
```

Configuration is loaded exclusively through `config/services.php` (`services.whatsapp`).

---

## 13. How to Send the First WhatsApp Message

1. Start Laravel:
   ```bash
   php artisan serve
   ```
2. **Note on Meta's 24-Hour Customer-Service Window:**
   - Business-initiated messages outside an active 24-hour customer reply window **must** use an approved template (`POST /api/whatsapp/send-template`).
   - Once the recipient replies on WhatsApp (opening the 24-hour customer-service window), send free-form text via:
     `POST /api/whatsapp/send`
     ```json
     {
       "to": "RECIPIENT_E164_PHONE",
       "message": "Hello from WhatsApp Cloud API"
     }
     ```
   - Include `Authorization: Bearer <WHATSAPP_API_ACCESS_TOKEN>`.

---

## 14. How to Send Template Messages

Send Meta's pre-approved `hello_world` template via `POST /api/whatsapp/send-template`:

```json
{
  "to": "RECIPIENT_E164_PHONE",
  "template_name": "hello_world",
  "language": "en_US"
}
```

For templates with body variables, supply `"parameters": ["Alice", "Order #1024"]` or a full Meta `"components"` array.

---

## 15. Webhook Configuration *(Manual in Meta + Implemented in Laravel)*

Laravel exposes:
- `GET /api/whatsapp/webhook` — handles Meta's `hub.mode`, `hub.verify_token`, and `hub.challenge` verification.
- `POST /api/whatsapp/webhook` — validates `X-Hub-Signature-256` via HMAC SHA-256, deduplicates by `wamid`, stores incoming messages, and updates message statuses.

In Meta Developer Dashboard:
1. Go to **WhatsApp -> Configuration -> Webhook -> Edit**.
2. **Callback URL:** `https://<your-ngrok-subdomain>.ngrok-free.app/api/whatsapp/webhook`
3. **Verify token:** Exact value of `WHATSAPP_VERIFY_TOKEN` in `.env`.
4. Click **Verify and save**.
5. Under **Webhook fields**, click **Manage** and subscribe to **`messages`**.

---

## 16. ngrok Configuration

1. Keep Laravel running locally on port `8000`:
   ```bash
   php artisan serve --port=8000
   ```
2. Start an HTTPS tunnel in a second terminal:
   ```bash
   ngrok http 8000
   ```
3. Copy the `https://....ngrok-free.app` forwarding URL shown by ngrok and use `<forwarding-url>/api/whatsapp/webhook` in the Meta Dashboard.
   - *Tip:* Free ngrok URLs change each time ngrok restarts; update the Meta Callback URL whenever you restart ngrok.

---

## 17. How to Receive Incoming Messages

1. With `php artisan serve`, `ngrok`, and the Meta `messages` webhook subscription active, send a WhatsApp message from your test recipient phone to Meta's test number.
2. Meta sends a signed `POST /api/whatsapp/webhook` request.
3. Check:
   - `storage/logs/whatsapp-*.log` for sanitized incoming message logs.
   - `GET /api/whatsapp/messages?direction=incoming` (or inspect `whatsapp_messages` and `whatsapp_webhook_events` tables in MySQL).

---

## 18. How to Verify Delivery Status

Never assume an HTTP `200` from `POST /messages` means the message reached the user's phone — it only means Meta **accepted** the request (`status = accepted`).

Real delivery status arrives asynchronously via `POST /api/whatsapp/webhook` (`statuses` array) and updates the `whatsapp_messages` row through:
- `sent` -> `delivered` -> `read` (or `failed` with `error_details`)

Query status anytime using:
- `GET /api/whatsapp/messages` (paginated, supports `?direction=`, `?status=`, `?message_type=`, `?phone=`, `?per_page=`)
- `GET /api/whatsapp/messages/{id}` (accepts numeric database `id` or Meta `wamid`)

---

## 19. Bruno Collection Import and Testing Instructions

1. Open **Bruno**.
2. Click **Open Collection** and select:
   `whatsapp-api-assignment/bruno/WhatsApp-Cloud-API`
3. Select the **Local** environment in the top-right dropdown.
4. Set environment variables in Bruno:
   - `base_url`: `http://127.0.0.1:8000`
   - `recipient_phone`: your verified E.164 test phone (digits only, e.g., `9198XXXXXXXX`)
   - `api_token`: exact value of `WHATSAPP_API_ACCESS_TOKEN` from `.env` (stored as a Bruno secret, never committed)
   - `verify_token`: exact value of `WHATSAPP_VERIFY_TOKEN` from `.env` (stored as a Bruno secret)
5. Run requests in order:
   1. `05-Webhook-Verification` (verifies `GET /api/whatsapp/webhook`)
   2. `02-Send-Template-Message` (sends `hello_world` and returns `wamid`)
   3. Reply on WhatsApp from the test phone, then run `01-Send-Text-Message`
   4. `03-Get-Message-History` & `04-Get-Message-Details`

---

## 20. Troubleshooting Common Errors

| Meta / HTTP Error | Cause | Resolution |
| --- | --- | --- |
| `401` (`invalid_access_token`, Meta `190`) | Temporary token expired (24h) or malformed | Regenerate token in Meta **API Setup** (or use a System User token) and update `WHATSAPP_TOKEN`. |
| `404` (`invalid_phone_number_id`, Meta `100/33`) | Wrong `WHATSAPP_PHONE_NUMBER_ID` or token lacks permission | Copy the exact Phone Number ID from **WhatsApp -> API Setup**. |
| `422` (`recipient_not_allowed`, Meta `131030`) | Sandbox recipient not added to allowed list | Add and OTP-verify the recipient phone in **WhatsApp -> API Setup -> Manage phone number list**. |
| `422` (`messaging_window_expired`, Meta `131047`) | >24 hours since customer's last incoming message | Use `POST /api/whatsapp/send-template` with an approved template. |
| `422` (`template_error`, Meta `132000-132016`) | Template missing, unapproved, wrong language code, or parameter mismatch | Verify template name, status (`Active`), and exact locale (e.g., `en_US`) in **WhatsApp Manager**. |
| `429` (`rate_limit_exceeded`) | App or Meta throughput rate limit reached | Back off and retry after the interval. |
| `504` (`network_timeout`) | Timeout contacting `graph.facebook.com` | Check internet/firewall or adjust `WHATSAPP_API_TIMEOUT`. |
| `403` (`invalid_webhook_signature`) | `WHATSAPP_APP_SECRET` mismatch or modified body | Verify `WHATSAPP_APP_SECRET` matches **App Settings -> Basic -> App Secret**. |
| `401` (`unauthorized`) on `/send` or `/messages` | Missing/wrong `Authorization: Bearer` header | Ensure Bruno `api_token` matches `.env` `WHATSAPP_API_ACCESS_TOKEN`. |

---

## 21. Security Practices

- All Meta secrets (`WHATSAPP_TOKEN`, `WHATSAPP_APP_SECRET`, `WHATSAPP_VERIFY_TOKEN`, `WHATSAPP_API_ACCESS_TOKEN`) live only in `.env`, which is listed in `.gitignore`.
- No secrets or raw authorization headers are written to logs or database tables.
- Incoming webhooks enforce `X-Hub-Signature-256` HMAC SHA-256 verification using `hash_equals()` on the raw request body.
- Outbound/read API endpoints require `WHATSAPP_API_ACCESS_TOKEN` via `AuthenticateApiKey` middleware (fail-closed if unset) and apply per-IP rate limiting (`whatsapp-send`: 30/min, `whatsapp-read`: 60/min, `whatsapp-webhook`: 300/min).
- Input validation strictly enforces E.164 phone formats, character limits, and template naming rules.

---

## 22. Production Deployment Considerations

- Replace temporary 24-hour tokens with a non-expiring **Meta System User** token scoped strictly to `whatsapp_business_messaging` and `whatsapp_business_management`.
- Run behind HTTPS with a valid TLS certificate (Meta requires HTTPS for webhook callbacks).
- Configure Laravel queue workers (`QUEUE_CONNECTION=database` or `redis`) if offloading heavy downstream business logic after webhook receipt so `POST /api/whatsapp/webhook` always responds well under Meta's timeout window.
- Add database backups, log rotation, and centralized monitoring/alerting on `failed` message rates and `whatsapp` channel errors.
- Apply `APP_ENV=production` and `APP_DEBUG=false` in production `.env`.
