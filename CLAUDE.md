# CLAUDE.md

Order & inventory REST API: Symfony 7.4, PHP 8.3, Doctrine ORM 3, MySQL 8.4, LexikJWT, Messenger. `README.md` has the endpoints, a walkthrough and the reasons behind each design choice. Read its "Decisions" and "Known problems" sections before changing behaviour.

If `CLAUDE.local.md` exists, read it too. It holds personal preferences that override this file.

## Commands

PHP, Composer and MySQL run only in Docker. Pass `-T` to `docker compose exec` when there is no TTY.

```bash
./bin/setup.sh admin@example.com                                   # first-time setup, idempotent
docker compose exec -T php php bin/console app:seed                # sample data for dev, idempotent, needs an admin
docker compose exec -T php php bin/phpunit [file] [--filter name]
docker compose exec -T php vendor/bin/php-cs-fixer fix --dry-run --diff
docker compose exec -T php vendor/bin/phpstan analyse --memory-limit=1G
docker compose exec -T php php bin/console doctrine:schema:validate --env=test
docker compose exec -T php php bin/console doctrine:migrations:diff
docker compose exec -T php php bin/console doctrine:migrations:migrate --no-interaction [--env=test]   # migrate both DBs
docker compose restart worker                                      # after any PHP change
```

## Before a change is done

- `composer validate`, the cs-fixer dry-run, PHPStan (level 8, no baseline), `schema:validate` and the full suite all pass. CI runs the same checks.
- `README.md` is updated if the change touches anything it describes.
- Don't silence PHPStan. Impossible states throw `\LogicException`. Tests narrow with `self::assertNotNull()`. If its container XML is stale, run `cache:warmup --env=test`.
- Any deprecation, notice or warning fails PHPUnit.
- Every PHP file starts with `declare(strict_types=1);`.
- After `composer require`, check `git diff` for stray Flex recipe output in `docker-compose.yml`, `.env` and `config/packages/*`.

## Rules the code depends on

**Input and output**
- Requests bind to DTOs in `src/Dto` through `#[MapRequestPayload]` / `#[MapQueryString]`. Never deserialize a request into an entity.
- A required DTO field has a nullable property plus `#[Assert\NotNull]`. Its getter returns the real type and throws `\LogicException` if it is read before validation.
- Responses use `$this->json($entity, $status, [], ['groups' => ...])`. A new output field needs `#[Groups]`.
- A new action needs `#[OA\Response]` attributes: the success model, plus a `ref` to `#/components/responses/*` for each error. `ApiDocTest` enforces this.

**Errors**
- Every `/api/` error has the shape `{"errors": {"<field>": ["message"]}}`. Errors that belong to no field use the key `general`.
- 422 means the input is malformed. 409 means the request conflicts with current state: a duplicate, too little stock, an illegal status transition, a lock timeout, or a delete blocked by a foreign key.
- Entities throw `\DomainException` and controllers map it to 409. For uniqueness, check first and also catch `UniqueConstraintViolationException`.

**Stock, orders, money**
- Change status only through `Order::changeStatus()`. Allowed transitions live in `OrderStatus::allowedTransitions()`.
- Code that changes stock runs in `wrapInTransaction()` and locks rows with `InventoryRepository::findAllByProductIdsForUpdate()`.
- Money is a `numeric-string` handled with bcmath at scale 2. Never use floats.
- A query that returns many products must `leftJoin('p.inventory', 'i')->addSelect('i')`. Without it, Doctrine runs one extra query per product.

**Messaging**
- Dispatch inside the same `wrapInTransaction()` as the state change, after the `flush()`. The queue table is the outbox.
- Messages are `final readonly` classes under `App\Message` and carry ids, not entities.
- Delivery is at-least-once, so handlers must be idempotent.
- Code that lowers available stock or raises the low-stock threshold dispatches `LowStockReached` when `isLowStock()` turns from false to true.
- `messenger_messages` comes from `migrations:diff`. Never write it by hand.

**Auth**
- Admin-only actions use `#[IsGranted('ROLE_ADMIN')]`. Order ownership goes through `OrderVoter`.
- Registration creates only customers. Admins come from `app:create-admin`.

## Tests

- `tests/Api` extends `ApiTestCase` and runs against real MySQL in `order_management_test`. A new table must be added to the list in `ClearsDatabase`.
- Assert on database rows, not on the response body. Failure tests assert that nothing changed in the DB.
- Test names describe exactly what the body does.
- Private helpers go at the top of the class.
- Verify each test by breaking the code it guards and confirming that only that test fails.
- README "Tests and quality" lists the remaining conventions.

## Docs

- `.env` is committed on purpose with local placeholder credentials. It is not a leaked secret.
