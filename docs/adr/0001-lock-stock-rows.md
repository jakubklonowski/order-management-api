# 1. Locking stock when placing an order

Date: 2026-09-06
Status: accepted

## Context

Two customers can order the last items at the same time. If the order code only reads
available stock and then writes the reservation, both requests can see enough stock
and the same items are sold twice.

## Decision

`OrderPlacer` runs in a transaction and locks the inventory rows with
`SELECT ... FOR UPDATE` before checking stock.

- Rows are locked one by one, sorted by product ID. With a `WHERE product_id IN (...)`
  clause the lock order depends on the query planner so two orders with the same
  products in a different order can deadlock.
- The locking query uses `HINT_REFRESH`. `Product::$inventory` is the inverse side of
  a one-to-one relation, so Doctrine already has the inventory in the identity map from
  an earlier read without a lock. Without the refresh, a request that waited for the lock
  gets that stale cached object and checks stock against old numbers.

## Consequences

- Orders for the same product wait for each other. Not a problem at this scale.
- An order that waits too long hits MySQL's lock wait timeout. The API answers 409
  ("try again"), not 500, and nothing is ordered.
- `OrderConcurrencyTest` holds the lock from a second connection and checks that the
  order request waits for it.
- Only order placement is locked. `PUT /api/inventory/{productId}` still reads and writes
  stock without a lock and can race with an order (see "Known problems" in the README).
