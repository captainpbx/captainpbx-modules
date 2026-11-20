# Captain Connect

Connect your own software to CaptainPBX: a CRM or helpdesk, a recording or transcription service,
a voice assistant, your reporting, or your own code.

## What an app can do

| Ability | What it gives the app |
|---|---|
| Receive call events | Call started, ringing, answered, held, transferred, ended; the final call record; voicemail; queues; Captain Code. By signed webhook, by reading the event list, or over a live WebSocket. |
| Look up extensions | The organization's extensions and their names. |
| Control calls | Click-to-call, hang up, transfer, record, keypad tones, listen / whisper / barge. |
| Hear live call audio | A copy of the call audio over WebSocket, in the standard JSON media-stream format. |
| Talk with callers | Two-way audio with the caller, for example a voice assistant. |
| Read call history | Call records, recordings and voicemail. |
| Change settings | Extensions, users, groups, ring groups and inbound numbers. |

## Where it shows up

**Integrations → Captain Connect** at `/captain-connect` (organization view), next to **System API**.
Provisioning (users, extensions, routes) belongs to the System API; Captain Connect is for live calls.
Every field has help text, and the webhook step and each call-flow step have a folded **How it works**
list that walks through the request, the answer and what happens when the app is slow or down.

## Set up (three steps)

1. **Integrations → Captain Connect → Apps → Connect an app.** Say what it is for, choose what it may do, and
   optionally give a webhook address. Copy the key that is shown once.
2. Check the key: `curl -H "Authorization: Bearer <access token>" https://<your-pbx>/api/v1/connect/me`
3. Receive events and call the API. The full reference (OpenAPI 3.1, with every webhook body) is on
   the **API reference** tab, or at `/api/docs/captainconnect`.

## Call flows

On the **Call flows** tab, each entry becomes a destination you can pick wherever calls are routed:

- **Ask an app**: the app answers, step by step, what to do (transfer, play a prompt, collect digits,
  read a number, hand over to a voice assistant, hang up, continue).
- **Look up caller, then continue**: the app returns the caller's name and, if it wants, where to send them.
- **Stream call audio to an app**: a listen-only copy of the audio; the call carries on.
- **Let an app talk with the caller**: two-way audio until the app hangs up.

Every entry has a fallback destination, so callers never hit silence when an app is slow or down.

## Webhooks

Each request carries `webhook-id`, `webhook-timestamp` and `webhook-signature`
(`v1,<base64 HMAC-SHA256 of id.timestamp.body>`, keyed with the base64 part of the `whsec_` secret).
Answer 2xx within 5 seconds. Failures are retried for about two days (5 s, 30 s, 2 min, 10 min,
30 min, 1 h, 3 h, 6 h, 12 h, 24 h); an app whose address has failed for three days is turned off,
with an alert. Events are kept for 7 days and can be read again with `GET /api/v1/connect/events?after=`.

## Screen pop

On **Settings**, give an address such as `https://crm.example.com/search?phone={from}`. When an
extension rings, the user portal of its users shows the caller with a button that opens it.

## How it runs

- Events come from the phone system's event service and are stored once, then sent by the
  `captainconnect-deliver` job (every minute, sending continuously).
- Call flows run in the generated dialplan; it asks this server over the loopback address.
- Live audio goes through the local media bridge (`captain-media-bridge`, 127.0.0.1:9093):

  ```
  caller ⇄ phone system ⇄ local audio socket (8 kHz, 16-bit) ⇄ media bridge ⇄ app wss:// (JSON frames, base64 μ-law 8 kHz, 20 ms)
  ```

  The bridge opens the app's WebSocket with the same three signature headers (signed with an empty
  body) and sends `connected`, `start`, `media` every 20 ms, `dtmf`, `mark` and `stop`. In talk mode the
  app sends `media` (queued up to five minutes, played 20 ms at a time), `mark` and `clear`, and closes
  the socket to hand the call to the next destination. Listen mode sends both sides mixed; the call
  is not affected if the app cannot be reached. Frame examples are on the **API reference** tab.

License: AGPL-3.0-or-later.
