<?php

declare(strict_types=1);

namespace App\Command;

use App\Dto\OrderItemRequest;
use App\Entity\Category;
use App\Entity\Inventory;
use App\Entity\Product;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Repository\ProductRepository;
use App\Repository\UserRepository;
use App\Service\OrderPlacer;
use App\Service\OrderStatusChanger;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Safe to re-run - all in one transaction.
 */
#[AsCommand(
    name: 'app:seed',
    description: 'Fills the dev database with sample data',
)]
final class SeedCommand extends Command
{
    private const SKU_PREFIX = 'SEED-';
    private const CUSTOMER_1 = 'customer1@example.com';
    private const CUSTOMER_2 = 'customer2@example.com';
    private const CUSTOMER_PASSWORD = 'pass1234';
    private const CUSTOMERS = [self::CUSTOMER_1, self::CUSTOMER_2];

    private const CATEGORIES = [
        'Tools' => null,
        'Hand tools' => 'Tools',
        'Power tools' => 'Tools',
        'Garden' => null,
        'Watering' => 'Garden',
        'Garden furniture' => 'Garden',
        'Kitchen' => null,
        'Cookware' => 'Kitchen',
    ];

    // The stock covers the cases worth trying:
    // SEED-006 has none
    // SEED-009 is brought exactly to its threshold by an order which queues the low-stock alert
    // SEED-010 is one unit above its threshold so a single order crosses it
    // SEED-011 has no stock row
    private const PRODUCTS = [
        'SEED-001' => ['Claw hammer', '19.99', 'Hand tools', [40, 5]],
        'SEED-002' => ['Screwdriver set', '24.50', 'Hand tools', [60, 10]],
        'SEED-003' => ['Adjustable wrench', '15.75', 'Hand tools', [35, 5]],
        'SEED-004' => ['Hand saw', '22.00', 'Hand tools', [25, 5]],
        'SEED-005' => ['Tape measure', '8.99', 'Hand tools', [80, 10]],
        'SEED-006' => ['Utility knife', '6.49', 'Hand tools', [0, 5]],
        'SEED-007' => ['Cordless drill', '89.90', 'Power tools', [30, 5]],
        'SEED-008' => ['Angle grinder', '64.00', 'Power tools', [20, 4]],
        'SEED-009' => ['Jigsaw', '75.50', 'Power tools', [8, 5]],
        'SEED-010' => ['Orbital sander', '54.99', 'Power tools', [6, 5]],
        'SEED-011' => ['Impact driver', '119.00', 'Power tools', null],
        'SEED-012' => ['Garden hose 25 m', '29.99', 'Watering', [50, 5]],
        'SEED-013' => ['Watering can', '12.49', 'Watering', [45, 5]],
        'SEED-014' => ['Sprinkler', '18.75', 'Watering', [30, 5]],
        'SEED-015' => ['Hose reel', '39.00', 'Watering', [15, 3]],
        'SEED-016' => ['Folding chair', '34.90', 'Garden furniture', [40, 5]],
        'SEED-017' => ['Garden table', '149.00', 'Garden furniture', [12, 2]],
        'SEED-018' => ['Sun lounger', '89.00', 'Garden furniture', [18, 3]],
        'SEED-019' => ['Parasol', '59.99', 'Garden furniture', [22, 4]],
        'SEED-020' => ['Frying pan 28 cm', '32.50', 'Cookware', [50, 5]],
        'SEED-021' => ['Stock pot 8 l', '44.90', 'Cookware', [25, 5]],
        'SEED-022' => ['Saucepan set', '79.00', 'Cookware', [20, 3]],
        'SEED-023' => ['Cast iron skillet', '49.99', 'Cookware', [30, 5]],
        'SEED-024' => ['Chef knife', '39.90', 'Kitchen', [35, 5]],
        'SEED-025' => ['Cutting board', '14.99', 'Kitchen', [60, 10]],
    ];

    // orders with order statuses to move them through
    private const ORDERS = [
        [self::CUSTOMER_1, ['SEED-001' => 2, 'SEED-005' => 1], []],
        [self::CUSTOMER_1, ['SEED-009' => 3, 'SEED-013' => 1], [OrderStatus::Confirmed]],
        [self::CUSTOMER_1, ['SEED-007' => 1], [OrderStatus::Confirmed, OrderStatus::Shipped]],
        [self::CUSTOMER_2, ['SEED-020' => 1, 'SEED-023' => 1, 'SEED-025' => 2], []],
        [self::CUSTOMER_2, ['SEED-016' => 4, 'SEED-017' => 1], [OrderStatus::Confirmed, OrderStatus::Shipped]],
        [self::CUSTOMER_2, ['SEED-002' => 1, 'SEED-012' => 2], [OrderStatus::Cancelled]],
    ];

    public function __construct(
        private readonly UserRepository $users,
        private readonly ProductRepository $products,
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly OrderPlacer $orderPlacer,
        private readonly OrderStatusChanger $statusChanger,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // to not accidentaly run seed in production environement
        if (!\in_array($this->environment, ['dev', 'test'], true)) {
            $io->error(sprintf('app:seed runs only in the dev and test environments, not in "%s"', $this->environment));

            return Command::FAILURE;
        }

        $admin = $this->users->findAdmins()[0] ?? null;
        if (null === $admin) {
            $io->error('No admin account exists, run app:create-admin first');

            return Command::FAILURE;
        }

        if ($this->products->hasSkuWithPrefix(self::SKU_PREFIX)) {
            $io->note('Sample data already present, nothing seeded');

            return Command::SUCCESS;
        }

        try {
            $this->em->wrapInTransaction(function () use ($admin): void {
                $this->seed($admin);
            });
        } catch (UniqueConstraintViolationException) {
            // unique email constraint is the only constraint that could fire this
            $io->error('A seeded customer email is already registered, nothing seeded');

            return Command::FAILURE;
        }

        $io->success(sprintf(
            'Seeded %d categories, %d products, %d customers and %d orders',
            \count(self::CATEGORIES),
            \count(self::PRODUCTS),
            \count(self::CUSTOMERS),
            \count(self::ORDERS),
        ));
        $io->table(
            ['Customer', 'Password'],
            array_map(static fn (string $email): array => [$email, self::CUSTOMER_PASSWORD], self::CUSTOMERS),
        );
        $io->note('The worker mails a confirmation for every seeded order and a low-stock alert for every product that crossed its threshold to Mailpit');

        return Command::SUCCESS;
    }

    private function seed(User $admin): void
    {
        $products = $this->seedCatalog();
        $customers = $this->seedCustomers();

        foreach (self::ORDERS as [$customerEmail, $lines, $statuses]) {
            $customer = $customers[$customerEmail] ?? throw new \LogicException(sprintf('Unknown customer "%s".', $customerEmail));

            $items = [];

            foreach ($lines as $sku => $quantity) {
                $items[] = self::item($products[$sku] ?? throw new \LogicException(sprintf('Unknown product "%s".', $sku)), $quantity);
            }

            $order = $this->orderPlacer->place($customer, $items);

            foreach ($statuses as $status) {
                $this->statusChanger->change($order, $status, OrderStatus::Cancelled === $status ? $customer : $admin);
            }
        }
    }

    /**
     * @return array<string, Product> keyed by SKU
     */
    private function seedCatalog(): array
    {
        $categories = [];

        foreach (self::CATEGORIES as $name => $parentName) {
            $category = new Category($name);

            if (null !== $parentName) {
                $category->setParent($categories[$parentName] ?? throw new \LogicException(sprintf('Category "%s" is listed before its parent "%s".', $name, $parentName)));
            }

            $this->em->persist($category);
            $categories[$name] = $category;
        }

        $products = [];

        foreach (self::PRODUCTS as $sku => [$name, $price, $categoryName, $stock]) {
            $product = new Product($name, $price, $sku, $categories[$categoryName]);
            $this->em->persist($product);
            $products[$sku] = $product;

            if (null !== $stock) {
                [$quantity, $lowStockThreshold] = $stock;
                $this->em->persist(new Inventory($product, $quantity, $lowStockThreshold));
            }
        }

        // product catalog needs to be in db first before stock changes
        $this->em->flush();

        return $products;
    }

    /**
     * @return array<string, User> keyed by email
     */
    private function seedCustomers(): array
    {
        $customers = [];

        foreach (self::CUSTOMERS as $email) {
            $customer = new User($email);
            $customer->setPassword($this->passwordHasher->hashPassword($customer, self::CUSTOMER_PASSWORD));
            $this->em->persist($customer);
            $customers[$email] = $customer;
        }

        $this->em->flush();

        return $customers;
    }

    private static function item(Product $product, int $quantity): OrderItemRequest
    {
        $item = new OrderItemRequest();
        $item->setProductId($product->getId());
        $item->setQuantity($quantity);

        return $item;
    }
}
