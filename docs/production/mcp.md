---
title: Optional MCP integration
description: Observe MCP v4 actions without granting access or changing write outcomes
weight: 33
---

# Optional MCP integration

The adapter requires separately installed `cboxdk/statamic-mcp` v4 and
`cboxdk/laravel-telemetry` 3.9.3 or newer. Enable it with
`STATAMIC_TELEMETRY_MCP_ENABLED=true`. It is disabled by default and does not
register MCP tools, read permissions or approval channels. Missing MCP leaves
ordinary Statamic telemetry working; an older SDK leaves the adapter inactive
and emits a configuration warning.

## Signals

| Signal | Meaning | Labels / attributes added by this adapter |
|---|---|---|
| `statamic.mcp.execute` span | Actual handler execution | `mcp.action`, `mcp.action_version`, `mcp.transport`, `mcp.outcome`, `mcp.effects`, `mcp.error_code` |
| `statamic.mcp.denied` span | Refused attempt | Same metadata |
| `statamic.mcp.replayed` span | Previously stored result returned without another write | Same metadata |
| `statamic.mcp.calls` counter | Terminal attempts, including denial and replay | action, transport, outcome, effects |
| `statamic.mcp.duration` histogram | Attempt duration in seconds | action, transport, outcome, effects |
| `statamic.mcp.response_bytes` histogram | Encoded response envelope bytes, when reported | action, transport, outcome, effects |
| `statamic.mcp.cache_duration` histogram | Deferred cache work in seconds | action, transport, outcome, effects |
| `statamic.mcp.grants` counter | Issuance, revocation or refresh replay detected | event, transport |
| `statamic.mcp.approvals` counter | Approval requested, approved, rejected, consumed or expired | event, action, via (`control_panel`, `authority`, `none`), reason (`person`, `stale`, `none`) |
| `statamic.mcp.rejections` counter | HTTP transport rejection (4xx) | status, error_code |

Action labels come from registered action identifiers, never content handles or
URLs. Operation, execution, grant, user, client, correlation and trace identifiers
do not become metric labels. Span error codes come from MCP's closed error enum;
unknown or missing codes become `none`. Arguments, results, credentials and exception messages are not
projected from MCP events. Native content-audit, ambient context and SDK root
hooks keep their independent settings; this adapter does not redact signals
produced by those other components.

HTTP execution spans keep the active request parent. Native Statamic content
spans become children of the action. Each outer stdio call gets an independent
trace and clears its context afterwards. Replay produces no new content-write
span. Event delivery is not exactly-once: the adapter keeps a bounded, in-memory
window of 1024 event IDs to suppress immediate duplicate delivery.

## Long-running stdio servers

`statamic-telemetry.mcp.flush_stdio` defaults to `true`: after each completed
outer call, the configured telemetry manager is flushed. Use the SDK's spool
exporter when network latency should not delay a tool response. Export failure
must not change the CMS result; delivery can still fail according to the
exporter's own retention and retry policy.

The adapter excludes `mcp:start` from native command profiling so the whole
server lifetime is not treated as one native profile. Keep application logging
and exporters off stdout: stdout carries MCP protocol frames. The adapter itself
writes no protocol output. Arbitrary host exporters and loggers remain the
operator's responsibility.

## Audit admission

MCP's registered writes require durable audit admission before their handlers run.
This is independent of telemetry and its enable flag. A failed audit admission
produces a denied attempt with no handler effects. If terminal audit fails after a
write, MCP's retained operation remains authoritative; telemetry must not encourage
a fresh write to compensate for a missing observation. Current output filtering
can fail after persistence, so inspect both `outcome` and `effects`: a failed attempt
may still report committed effects.

## Coverage

Every statamic-mcp v4 tool call is observed: the built-in tools
(`statamic-entries`, `statamic-terms` and the rest, as `statamic-mcp/{domain}/{action}`)
and actions other packages register. Approvals are counted, never traced, and
carry no approval id or person. The integration suite runs the adapter against
statamic-mcp's own `statamic-entries` tool, including an idempotent replay, as
well as native entry events, prepared writes, disabled/missing MCP, redaction
failure and a throwing exporter.
