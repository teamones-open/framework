# Teamones framework maintenance

## 3.0.16 - 2026-12-23

- Rebuild route and module state for each HTTP request. Reuse a cached handler only when the app, controller, action and route middleware still match. Bound the cache even when a handler throws.
- Clear parsed request state and clean up owned uploads when an exception escapes App::onMessage(), including fragmented Workerman cache hits.
- Reuse at most one synchronous append stream per file logger on eligible Linux CLI paths. Preserve locking, rotation, flushes and the existing log format; reopen after a fork or file replacement.
- Add regression coverage for dispatch replay, failure recovery and log stream lifecycle. No changes to SQL parsing or dependency constraints.

## 3.0.15 - 2026-12-23

- Drop parsed input, dispatch metadata, filters and request identities from Workerman's cloned HTTP request cache entries. Preserve the wire buffer and chunk trailers for replay.
- Keep ownership of temporary uploads with the active request. Direct destruction of an active request still delegates to Workerman without discarding its cleanup metadata.
- Add 8 regression cases covering repeated parsing, request isolation and multipart cleanup. Verified with Workerman 5.2.3 and PHP 8.5.14/E_ALL using the SaaS dependency set.

## 3.0.14 - 2026-10-28

- Serialize log-directory creation, size checks, rotation and writes across cooperating worker processes using a stable directory lock outside rotated files.
- Use unique archive names to retain multiple rotations within one second; preserve the existing message format and configuration interface.
- Keep PHP 8.5/E_ALL diagnostics active. No warning suppression or vendor-only patch.
- Focused regression: 3 cases / 202 assertions, including 6 workers writing 180 unique records. The concurrency test requires Linux with pcntl.
