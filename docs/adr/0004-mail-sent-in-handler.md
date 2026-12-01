# 4. Sending mail inside the message handler

Date: 2026-11-01
Status: accepted

## Context

Symfony Mailer can send each email as a separate Messenger message. If that message goes
to a queue, the handler and the email are two independent jobs. The handler can succeed
while the email fails, or the handler can be retried and queue the same email again.

## Decision

`framework.mailer.message_bus` is set to `false`. The mailer sends directly, inside the
handler, so a failed send fails the handler and the whole message is retried (3 times,
then it goes to the `failed` queue).

This matters for `SendOrderConfirmation`, which sets `confirmationSentAt` right after
sending. If the mail were queued separately, that value would be set before anything
was sent.

Today nothing routes `SendEmailMessage` (only `App\Message\*` goes to `async`), so the
mail would be sent at once even with the bus. The setting keeps it that way if someone
adds a broader routing rule.

## Consequences

- One message per email, retried as one unit. A send that keeps failing puts the whole
  message in the `failed` queue.
- Delivery is at-least-once. If the worker stops after the mail is sent and before
  `confirmationSentAt` is saved, the customer gets the confirmation twice.
