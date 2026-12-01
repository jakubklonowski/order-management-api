# 2. One error format, 409 vs 422

Date: 2026-09-08
Status: accepted

## Context

Symfony's default error responses, the validator and the JWT bundle all use different
formats. A client should not need different code for each of them.

## Decision

Every error under `/api` returns:

```json
{"errors": {"field": ["message"]}}
```

Errors not tied to a field (404, 405, bad token, 500) use the key `general`.
No request field is named `general`.

Two listeners are needed: `ApiExceptionListener` for Symfony exceptions and
`JwtFailureListener` for the JWT bundle, which reports failures through its own events.

Status codes:
- **422**: the data is invalid and the same request will never succeed.
- **409**: the data is valid but the current state blocks it, e.g. a duplicate SKU or not
  enough stock. The same request could succeed if the state changes.

## Consequences

- One error handler is enough on the client side.
- Exception messages are replaced with the standard status text ("Not Found", "Internal
  Server Error") so internal details do not leak. The JWT bundle's own short messages
  (missing, invalid or expired token) are kept, because they say nothing about the internals.
- `ErrorContractTest` checks the format for every kind of error.
