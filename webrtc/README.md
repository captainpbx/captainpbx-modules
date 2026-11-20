# WebRTC

Module id: `webrtc` · version 1.0.1

Platform settings for the browser phone: the secure WebSocket path from nginx to Asterisk, ICE servers, and the session API the portal softphone uses to register.

## Good to know

- The softphone UI lives in the portal module; this module serves its configuration.
- Browser devices are created by the devices module with WebRTC-safe options.

## Where it shows up

- Platform → Browser phone at `/webrtc`, needs `webrtc.admin`
- Pages: [`WebrtcPage.tsx`](frontend/WebrtcPage.tsx)

## HTTP API

Base path `/api/v1/webrtc`. The browser uses the session cookie and sends the CSRF token on writes; API clients send `Authorization: Bearer <access token>` from an API token.

| Method | Path |
| --- | --- |
| POST | `/api/v1/webrtc/session` |
| GET | `/api/v1/webrtc/settings` |
| PUT | `/api/v1/webrtc/settings` |
| GET | `/api/v1/webrtc/status` |

## Requirements

- Depends on: [`tenants`](../tenants/), [`asterisk`](../asterisk/), [`extensions`](../extensions/), [`devices`](../devices/), [`certs`](../certs/)
- Permissions: `webrtc.read`, `webrtc.write`, `webrtc.admin`

## Layout

```
webrtc/
  module.json        manifest: id, version, dependencies, permissions, menu
  backend/           PHP: http, service
  frontend/          React pages and styles
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
