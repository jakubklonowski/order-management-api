# 3. Database table as the message queue

Date: 2026-11-01
Status: accepted

## Context

After an order is placed an email must be sent. If the message goes to an external
broker the order can be saved without the message being sent or the message can be
sent for an order that was rolled back.

## Decision

Messenger uses the Doctrine transport, on the same database connection as the ORM.
`OrderPlacer` dispatches `OrderPlaced` inside its transaction so the message is an
`INSERT` in that transaction. The order and its message are saved together or not at all
(transactional outbox without a separate relay process).

The worker sees a message only after the transaction that inserted it has committed. If
the order is rolled back, the message goes with it.

The queue table is created by a migration, so the transport is set to `auto_setup=0`
and never creates it at runtime. This keeps the schema in one place. It also keeps a
`CREATE TABLE` from running inside the order transaction, because MySQL commits the open
transaction on any DDL statement.

## Consequences

- No extra service to run.
- The worker polls the table, and each message costs an insert, an update and a delete.
  This may need to change if traffic grows a lot.
- Moving to a real broker later means keeping this table on the sending side and adding
  a relay that forwards messages from it.
- `OutboxTest` checks that a rolled back transaction leaves no message.
