# Order & Inventory Management API

[![CI](https://github.com/jakubklonowski/order-management-api/actions/workflows/ci.yml/badge.svg)](https://github.com/jakubklonowski/order-management-api/actions/workflows/ci.yml)

REST API for orders and stock in a small e-commerce shop.

Symfony 7.4, PHP 8.3, Doctrine ORM 3, MySQL 8.4, JWT (LexikJWTAuthenticationBundle),
Symfony Messenger, Mailer, OpenAPI docs (NelmioApiDocBundle). Runs in Docker.

I built this project with Claude Code as a coding assistant. I made the design decisions
and checked its output, and the tests, PHPStan and CI check the code; `CLAUDE.md` holds
the rules it follows in this repo.

## Running

Only Docker is needed.

```bash
git clone https://github.com/jakubklonowski/order-management-api
cd order-management-api
./bin/setup.sh admin@example.com
```

The script starts the containers, installs dependencies, migrates the databases,
generates the JWT keys, creates an admin account (it asks for the password) and loads
sample data. It can be run again safely.

| Service | Address |
|---|---|
| API | http://localhost:8080 |
| Swagger UI | http://localhost:8080/api/doc |
| Mailpit | http://localhost:8025 |
| Adminer | http://localhost:8081 |

## Trying it

Setup already loaded sample data. Running the seed command again does nothing if the data is already in the database:

```bash
docker compose exec php php bin/console app:seed
```

It creates:

- 8 categories and 25 products (one is sold out and one has no stock record)
- six orders from two customers, in every status
- one product (SEED-010 Orbital sander) just above its low-stock threshold, so one order triggers
  the alert email
- two customer accounts, `customer1@example.com` and `customer2@example.com`, both with
  the password `pass1234`

Open Swagger UI, call `POST /api/login`, click **Authorize** and paste the token.
Use the admin account from setup for admin calls.

Things to try:

- place an order, then check its email in Mailpit
- move it `pending → confirmed → shipped` as admin and look at `GET /api/inventory/{productId}`
- order more than is in stock (409), get another user's order (403), send the price as a number (422)

## Endpoints

All endpoints except register and login need a JWT.

| resource | endpoints | access |
|---|---|---|
| auth | `POST /api/register`, `POST /api/login` | public |
| categories | list, get, create, update, delete | read: user, write: admin |
| products | list, get, create, update, delete | read: user, write: admin |
| inventory | `GET`, `PUT /api/inventory/{productId}` | admin |
| orders | create, list, get, `GET /{id}/history`, `POST /{id}/cancel` | owner or admin |
| | `PUT /api/orders/{id}/status` | admin |

Registration only creates customers. Admins are created with
`docker compose exec php php bin/console app:create-admin <email>`.

## How it works

**Stock** - inventory has `quantity` (what is in the warehouse) and `reservedQuantity`
(what orders have claimed). An order reserves stock, cancelling releases it, shipping
removes it from both. Orders go `pending → confirmed → shipped`; `cancelled` is possible
from `pending` and `confirmed`. Every status change is saved to the order history with
the user who made it.

**Emails** - a Messenger worker sends an order confirmation to the customer and a
low-stock alert to admins. The alert is sent only when available stock drops to the
threshold or below, not on every order after that.

**Errors** - every error has the same shape: `{"errors": {"field": ["message"]}}`.
Errors not tied to a field use the key `general`.

**Prices** - strings and `DECIMAL(10,2)`, calculated with bcmath, never with floats.

**DTOs on input** - requests are mapped to DTOs, never to entities.

**Price snapshots per order** - an order item keeps the price from the moment of purchase.

The bigger decisions are described in [docs/adr](docs/adr):

1. [Locking stock when placing an order](docs/adr/0001-lock-stock-rows.md)
2. [One error format, 409 vs 422](docs/adr/0002-error-format.md)
3. [Database table as the message queue](docs/adr/0003-doctrine-transport-outbox.md)
4. [Sending mail inside the message handler](docs/adr/0004-mail-sent-in-handler.md)

## Tests and quality

```bash
docker compose exec php php bin/phpunit
docker compose exec php vendor/bin/phpstan analyse --memory-limit=1G
docker compose exec php vendor/bin/php-cs-fixer fix --dry-run --diff
```

Unit tests, kernel tests for the worker and command, and API tests against a real MySQL
database. API tests check database rows, not only the response. `OrderConcurrencyTest`
uses a second DB connection to check that an order really waits for the stock lock.

PHPStan is on level 8 with no baseline. CI runs code style, PHPStan, schema validation
and tests on every push.

## Known problems

- `PUT /api/inventory/{productId}` reads and writes stock without a lock, so it can race
  with an order. Placing orders is locked.
- Slow on Docker Desktop for Windows because of the file system between Windows and the VM.
  Not an issue on Linux.

## Plans

- Infection (mutation testing)
- Promo codes
- Locking in the inventory endpoint
