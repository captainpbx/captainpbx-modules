# Developer Events

Module id: `developer-events` · version 0.0.1 · not implemented yet

Planned webhook and event-stream subscriptions for integrations. This module is not implemented yet; the directory holds the manifest so the catalog and dependency checks know about it.

## Good to know

- `"implemented": false` in `module.json`, so the loader skips it.
- Ideas and feedback are welcome in the issue tracker.

## Requirements

- Depends on: [`core`](../core/), [`tenants`](../tenants/)
- Permissions: `developer_events.read`, `developer_events.write`, `developer_events.admin`

## Layout

```
developer-events/
  module.json        manifest: id, version, dependencies, permissions, menu
  i18n/              UI strings (de, en, es, fr, it, pt-BR, zh-CN)
```

## License

GNU AGPL v3.0 or later with additional terms. See [LICENSE](../LICENSE), [NOTICE](../NOTICE), [TRADEMARKS.md](../TRADEMARKS.md) and [DISCLAIMER.md](../DISCLAIMER.md) at the repository root.
