<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Command\SeedCommand;
use App\Entity\Category;
use App\Entity\Inventory;
use App\Entity\Order;
use App\Entity\Product;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Enum\UserRole;
use App\Message\OrderPlaced;
use App\Repository\ProductRepository;
use App\Repository\UserRepository;
use App\Service\OrderPlacer;
use App\Service\OrderStatusChanger;
use App\Tests\ClearsDatabase;
use App\Tests\UsesMessenger;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SeedCommandTest extends KernelTestCase
{
    use ClearsDatabase;
    use UsesMessenger;

    private const TABLES = [
        'order_status_history',
        'order_items',
        'orders',
        'inventory',
        'products',
        'categories',
        'promo_codes',
        'users',
        'messenger_messages',
    ];

    private CommandTester $tester;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->clearDatabase($this->em);

        $this->tester = new CommandTester(
            (new Application($kernel))->find('app:seed')
        );
    }

    private function createUser(string $email, UserRole $role): void
    {
        $this->em->persist(new User($email, $role));
        $this->em->flush();
    }

    private function seed(): void
    {
        $this->createUser('admin@domain.pl', UserRole::Admin);

        self::assertSame(Command::SUCCESS, $this->tester->execute([]));

        $this->em->clear();
    }

    /**
     * @return array<string, int>
     */
    private function rowCounts(): array
    {
        $counts = [];

        foreach (self::TABLES as $table) {
            $counts[$table] = (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table);
        }

        return $counts;
    }

    /**
     * Every table empty except those given.
     *
     * @param array<string, int> $expected
     */
    private function assertEmptyExcept(array $expected = []): void
    {
        foreach ($this->rowCounts() as $table => $count) {
            self::assertSame($expected[$table] ?? 0, $count, $table);
        }
    }

    public function testRefusesWithoutAdminAndStoresNothing(): void
    {
        self::assertSame(Command::FAILURE, $this->tester->execute([]));

        $this->assertEmptyExcept();
    }

    public function testSeedsCatalogStockCustomersAndOrders(): void
    {
        $this->seed();

        $expected = [
            'categories' => 8,
            'products' => 25,
            'inventory' => 24,
            'users' => 3, // admin + two customers
            'orders' => 6,
            'order_items' => 12,
            'order_status_history' => 12,
        ];

        self::assertEquals($expected, array_intersect_key($this->rowCounts(), $expected));
    }

    public function testSeedsOrderInEveryStatus(): void
    {
        $this->seed();

        $orders = $this->em->getRepository(Order::class)->findAll();
        $statuses = array_map(static fn (Order $order): OrderStatus => $order->getStatus(), $orders);

        foreach (OrderStatus::cases() as $status) {
            self::assertContains($status, $statuses);
        }

        foreach ($orders as $order) {
            $last = $order->getStatusHistory()->last();

            self::assertNotFalse($last);
            self::assertSame($order->getStatus(), $last->getStatus());
        }
    }

    public function testReservedQuantityMatchesOpenOrders(): void
    {
        $this->seed();

        $held = [];

        foreach ($this->em->getRepository(Order::class)->findAll() as $order) {
            if (!\in_array($order->getStatus(), [OrderStatus::Pending, OrderStatus::Confirmed], true)) {
                continue;
            }

            foreach ($order->getItems() as $item) {
                $productId = $item->getProduct()->getId();
                self::assertNotNull($productId);

                $held[$productId] = ($held[$productId] ?? 0) + $item->getQuantity();
            }
        }

        // with no open orders every inventory would be compared with zero and the test would prove nothing
        self::assertNotEmpty($held);

        foreach ($this->em->getRepository(Inventory::class)->findAll() as $inventory) {
            $productId = $inventory->getProductId();
            self::assertNotNull($productId);

            self::assertSame($held[$productId] ?? 0, $inventory->getReservedQuantity());
        }
    }

    public function testSecondRunSeedsNothing(): void
    {
        $this->seed();
        $afterFirstRun = $this->rowCounts();

        // a second run that tried to seed would fail and rollback so the counts alone would not catch it
        self::assertSame(Command::SUCCESS, $this->tester->execute([]));

        self::assertSame($afterFirstRun, $this->rowCounts());
    }

    public function testSeedsDespiteHandMadeProduct(): void
    {
        $category = new Category('Tools');
        $this->em->persist($category);
        $this->em->persist(new Product('Hammer', '19.99', 'SKU-1', $category));
        $this->em->flush();

        $this->seed();

        self::assertSame(26, $this->rowCounts()['products']);
    }

    public function testQueuesConfirmationForEverySeededOrder(): void
    {
        $this->seed();

        $orderIds = array_map(
            static fn (Order $order): ?int => $order->getId(),
            $this->em->getRepository(Order::class)->findAll(),
        );

        // with no orders both lists would be empty and equal
        self::assertNotEmpty($orderIds);

        $confirmedIds = [];

        foreach ($this->queuedMessages() as $message) {
            if ($message instanceof OrderPlaced) {
                $confirmedIds[] = $message->orderId;
            }
        }

        self::assertEqualsCanonicalizing($orderIds, $confirmedIds);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function environmentsOtherThanDevAndTest(): iterable
    {
        yield 'prod' => ['prod'];
        yield 'staging' => ['staging'];
    }

    #[DataProvider('environmentsOtherThanDevAndTest')]
    public function testRefusesOutsideDevAndTestAndStoresNothing(string $environment): void
    {
        // admin exists so only the environment can stop it
        $this->createUser('admin@domain.pl', UserRole::Admin);

        $container = static::getContainer();
        $tester = new CommandTester(new SeedCommand(
            $container->get(UserRepository::class),
            $container->get(ProductRepository::class),
            $this->em,
            $container->get(UserPasswordHasherInterface::class),
            $container->get(OrderPlacer::class),
            $container->get(OrderStatusChanger::class),
            $environment,
        ));

        self::assertSame(Command::FAILURE, $tester->execute([]));

        $this->assertEmptyExcept(['users' => 1]);
    }

    public function testExistingSeedCustomerRollsBackWholeSeed(): void
    {
        $this->createUser('admin@domain.pl', UserRole::Admin);
        $this->createUser('customer2@example.com', UserRole::Customer);

        self::assertSame(Command::FAILURE, $this->tester->execute([]));

        $this->assertEmptyExcept(['users' => 2]);
    }

    public function testSeededCustomersPasswordHashVerifiesWithDocumentedPassword(): void
    {
        $this->seed();

        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        foreach (['customer1@example.com', 'customer2@example.com'] as $email) {
            $customer = $this->em->getRepository(User::class)->findOneByEmail($email);

            self::assertNotNull($customer);
            self::assertTrue($hasher->isPasswordValid($customer, 'pass1234'));
        }
    }
}
