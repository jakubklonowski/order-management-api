<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Entity\User;
use App\Enum\UserRole;
use App\Tests\ClearsDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CreateAdminCommandTest extends KernelTestCase
{
    use ClearsDatabase;

    private const EMAIL = 'admin@domain.pl';
    private const PASSWORD = 'pass1234';
    private const ATTEMPTS = 3;

    private CommandTester $tester;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->clearDatabase($this->em);

        $this->tester = new CommandTester(
            (new Application($kernel))->find('app:create-admin')
        );
    }

    private function runCommand(string $email = self::EMAIL, string $password = self::PASSWORD, ?string $confirm = null): int
    {
        // the same pair on every attempt so the command rejects what was typed and not an empty answer from drained input
        $this->tester->setInputs(array_merge(...array_fill(0, self::ATTEMPTS, [$password, $confirm ?? $password])));

        return $this->tester->execute(['email' => $email]);
    }

    private function assertUsersStored(int $expected): void
    {
        $this->em->clear();
        self::assertCount($expected, $this->em->getRepository(User::class)->findAll());
    }

    public function testCreatesUserWithAdminRole(): void
    {
        self::assertSame(Command::SUCCESS, $this->runCommand());

        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneByEmail(self::EMAIL);

        self::assertNotNull($user);
        self::assertSame(UserRole::Admin, $user->getRole());
        self::assertContains('ROLE_ADMIN', $user->getRoles());
    }

    public function testStoresHashedPassword(): void
    {
        self::assertSame(Command::SUCCESS, $this->runCommand());

        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneByEmail(self::EMAIL);

        self::assertNotNull($user);
        self::assertStringStartsWith('$', $user->getPassword());
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($user, self::PASSWORD));
        self::assertStringNotContainsString(self::PASSWORD, $this->tester->getDisplay());
    }

    public function testRejectsMismatchedConfirmation(): void
    {
        self::assertSame(Command::FAILURE, $this->runCommand(confirm: 'different'));

        $this->assertUsersStored(0);
    }

    public function testRejectsDuplicateEmail(): void
    {
        self::assertSame(Command::SUCCESS, $this->runCommand());
        self::assertSame(Command::FAILURE, $this->runCommand());

        $this->assertUsersStored(1);
    }

    public function testRejectsInvalidEmail(): void
    {
        self::assertSame(Command::FAILURE, $this->runCommand(email: 'not-an-email'));

        $this->assertUsersStored(0);
    }

    public function testRejectsShortPassword(): void
    {
        self::assertSame(Command::FAILURE, $this->runCommand(password: 'short'));

        $this->assertUsersStored(0);
    }

    public function testRejectsWhitespaceOnlyPassword(): void
    {
        self::assertSame(Command::FAILURE, $this->runCommand(password: str_repeat(' ', 8)));

        $this->assertUsersStored(0);
    }

    public function testFailsWithoutAnInteractiveTerminal(): void
    {
        $exitCode = $this->tester->execute(['email' => self::EMAIL], ['interactive' => false]);

        self::assertSame(Command::FAILURE, $exitCode);

        $this->assertUsersStored(0);
    }

    public function testTrimsSurroundingWhitespaceFromEmail(): void
    {
        self::assertSame(Command::SUCCESS, $this->runCommand(email: '  '.self::EMAIL.'  '));

        $this->em->clear();
        self::assertNotNull($this->em->getRepository(User::class)->findOneByEmail(self::EMAIL));
    }

    public function testTreatsPaddedEmailAsDuplicate(): void
    {
        self::assertSame(Command::SUCCESS, $this->runCommand());
        self::assertSame(Command::FAILURE, $this->runCommand(email: '  '.self::EMAIL.'  '));

        $this->assertUsersStored(1);
    }

    public function testAsksAgainAfterTooShortPassword(): void
    {
        $this->tester->setInputs(['short', 'short', self::PASSWORD, self::PASSWORD]);

        self::assertSame(Command::SUCCESS, $this->tester->execute(['email' => self::EMAIL]));

        // text wrap because of terminal width failed this test at least once
        self::assertStringContainsString('Password must be at least 8 characters.', (string) preg_replace('/\s+/', ' ', $this->tester->getDisplay()));
        $this->assertUsersStored(1);
    }

    public function testAsksAgainAfterMismatchedConfirmation(): void
    {
        $this->tester->setInputs([self::PASSWORD, 'different', self::PASSWORD, self::PASSWORD]);

        self::assertSame(Command::SUCCESS, $this->tester->execute(['email' => self::EMAIL]));

        self::assertStringContainsString('Passwords do not match', $this->tester->getDisplay());
        $this->assertUsersStored(1);
    }

    public function testGivesUpAfterThreeRejectedPasswords(): void
    {
        // the 4th pair would be accepted so only the limit keeps the admin from being created
        $this->tester->setInputs(['short', 'short', 'short', 'short', 'short', 'short', self::PASSWORD, self::PASSWORD]);

        self::assertSame(Command::FAILURE, $this->tester->execute(['email' => self::EMAIL]));

        $this->assertUsersStored(0);
    }
}
