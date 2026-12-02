# End-to-End Demonstration Guide

Use this guide to present and verify the working WhatsApp Business Cloud API integration during your technical interview or submission walkthrough.

> **Important:** Complete `.env` configuration, MySQL migration, Meta Developer Dashboard setup, and ngrok tunneling before starting the live demonstration. Do not expose real tokens or secrets on screen.

---

## Step-by-Step Live Demonstration Script

### 1. Open the Meta Developer Dashboard
- Navigate to [developers.facebook.com](https://developers.facebook.com/) and open your Meta App.

### 2. Show the WhatsApp Product and Test Phone Number
- Open **WhatsApp -> API Setup**.
- Point out:
  - The Meta-assigned **Test Phone Number** (From).
  - Your verified personal phone number listed in **To -> Manage phone number list**.

### 3. Show Configured API Credentials Safely (Without Exposing Secrets)
- Open `.env.example` or show `config/services.php` (`services.whatsapp`) in your editor to demonstrate how `WHATSAPP_TOKEN`, `WHATSAPP_PHONE_NUMBER_ID`, `WHATSAPP_BUSINESS_ACCOUNT_ID`, `WHATSAPP_VERIFY_TOKEN`, `WHATSAPP_APP_SECRET`, and `WHATSAPP_API_VERSION=v26.0` are injected from `.env`.
- If showing `.env`, keep secret values masked or off-screen.

### 4. Start the Laravel Application
```bash
cd whatsapp-api-assignment
php artisan migrate:status
php artisan serve --port=8000
```
- Confirm `GET http://127.0.0.1:8000/up` responds healthy.

### 5. Start ngrok
In a second terminal:
```bash
ngrok http 8000
```
- Show the live `https://...ngrok-free.app` forwarding URL.

### 6. Show Webhook Configuration in Meta Dashboard
- Open **WhatsApp -> Configuration -> Webhook**.
- Point out:
  - **Callback URL:** `https://<your-ngrok-domain>/api/whatsapp/webhook`
  - **Subscribed field:** `messages`
- Optionally run `05-Webhook-Verification` in Bruno to demonstrate `GET /api/whatsapp/webhook` returning the `hub.challenge` value (`200 OK`) and failing with `403` when `hub.verify_token` is altered.

### 7. Open Bruno
- Open the `WhatsApp-Cloud-API` collection with the **Local** environment selected (`api_token` configured as a hidden secret variable).

### 8. Send the `hello_world` Template Message
- Open **`02-Send-Template-Message`** (`POST {{base_url}}/api/whatsapp/send-template`).
- Payload:
  ```json
  {
    "to": "{{recipient_phone}}",
    "template_name": "hello_world",
    "language": "en_US"
  }
  ```
- Click **Send**.

### 9. Show the Successful API Response and `wamid`
- Highlight the `200 OK` response:
  - `data.wamid` (`wamid.HBg...`)
  - `data.status: "accepted"` (noting that `accepted` only means Meta queued the request—not final delivery)
  - `meta_response` showing Meta's actual Graph API response payload.

### 10. Show the Actual WhatsApp Message Received on the Recipient Phone
- Show the physical phone (or WhatsApp Desktop/screen mirror) displaying the received `Hello World` template message from Meta's test number.

### 11. Send an Incoming WhatsApp Message from the Recipient Phone
- Reply directly from the test phone to Meta's test number (e.g., `"Hello back! Testing incoming webhook"`).
- This both triggers an incoming webhook AND opens the 24-hour customer-service window.
- Optionally run **`01-Send-Text-Message`** (`POST /api/whatsapp/send`) in Bruno right afterward to prove free-form text works inside the active 24-hour window.

### 12. Show Incoming Webhook Payload in Laravel Logs and Database
- Show `storage/logs/whatsapp-YYYY-MM-DD.log` recording the incoming message (with masked phone numbers and zero leaked tokens).
- Run **`03-Get-Message-History`** (`GET /api/whatsapp/messages`) in Bruno or query MySQL:
  - `whatsapp_messages` contains both the `outgoing` template/text rows and the `incoming` reply row.
  - `whatsapp_webhook_events` contains the deduplicated webhook audit events.

### 13. Show Message Delivery Status Updates
- Run **`04-Get-Message-Details`** (`GET /api/whatsapp/messages/{{message_id}}`) for the outgoing template `id` or `wamid`.
- Point out `status` updated asynchronously from `accepted` -> `sent` -> `delivered` -> `read` (along with `status_updated_at`) via Meta's `POST /api/whatsapp/webhook` status callbacks.

---

## Screenshots Checklist

Capture and include these screenshots in your submission package:

- [ ] **01 - Meta App & API Setup:** WhatsApp Test Phone Number, Phone Number ID, WABA ID (with Access Token blurred/masked).
- [ ] **02 - Meta Webhook Configuration:** Callback URL showing ngrok HTTPS URL and `messages` webhook subscription enabled.
- [ ] **03 - Terminal Running Laravel & ngrok:** `php artisan serve` and `ngrok http 8000` active side-by-side.
- [ ] **04 - Bruno Send Template (`hello_world`):** Request body + `200 OK` JSON response showing `wamid`.
- [ ] **05 - Recipient Phone Screenshot:** Actual WhatsApp `hello_world` message received and user reply sent back.
- [ ] **06 - Bruno Send Text Message (Inside 24h Window):** `POST /api/whatsapp/send` returning `200 OK` + `wamid`.
- [ ] **07 - Message History & Delivery Status:** `GET /api/whatsapp/messages` showing `incoming` + `outgoing` rows with `delivered` / `read` status.
- [ ] **08 - MySQL Database View:** `whatsapp_messages` and `whatsapp_webhook_events` tables populated.
- [ ] **09 - Laravel Log Snippet:** `storage/logs/whatsapp-*.log` showing clean structured logs with no exposed tokens.
- [ ] **10 - Security Verification (Optional Bonus):** Invalid `X-Hub-Signature-256` returning `403` and missing API token returning `401`.

---

## Suggested Short Video Recording Sequence (2–3 Minutes)

1. **0:00–0:25 — Architecture & Security Intro:** Briefly show `routes/api.php`, `WhatsAppService.php`, `VerifyWhatsAppWebhookSignature.php`, and `.env.example` (no real secrets visible).
2. **0:25–0:45 — Meta Dashboard & ngrok:** Show Meta **API Setup**, **Webhook** configuration pointing to ngrok, and `ngrok http 8000` running.
3. **0:45–1:25 — Outbound Template Message:** Run `02-Send-Template-Message` in Bruno, highlight the returned `wamid`, and show the message arriving on the WhatsApp phone.
4. **1:25–2:05 — Inbound Reply & 24h Window Text:** Reply from the phone, show the incoming webhook log + DB record, then send a free-form text via `01-Send-Text-Message`.
5. **2:05–2:40 — Delivery Status & History Verification:** Call `03-Get-Message-History` and `04-Get-Message-Details` in Bruno to show `delivered`/`read` status tracking and pagination.
