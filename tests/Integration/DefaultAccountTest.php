<?php

namespace Wexample\SymfonyUser\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Wexample\SymfonyHelpers\Helper\RoleHelper;
use Wexample\SymfonyUser\Event\SecurityEvent;
use Wexample\SymfonyUser\Security\Token\DefaultAccountToken;
use Wexample\SymfonyUser\Service\DefaultAccountService;
use Wexample\SymfonyUser\Tests\Fixtures\App\DefaultAccountAppKernel;
use Wexample\SymfonyUser\Tests\Fixtures\App\Entity\User;
use Wexample\SymfonyUser\Tests\Traits\DatabaseTestTrait;

/**
 * The firewall lists DefaultAccountAuthenticator: a request without a session
 * is the default account's, as long as `default_account.username` names one.
 */
class DefaultAccountTest extends WebTestCase
{
    use DatabaseTestTrait;

    protected KernelBrowser $client;

    protected EntityManagerInterface $entityManager;

    /**
     * @var list<SecurityEvent>
     */
    protected array $events = [];

    protected static function getKernelClass(): string
    {
        return DefaultAccountAppKernel::class;
    }

    protected function setUp(): void
    {
        $this->start('jane');
    }

    protected function tearDown(): void
    {
        unset($_ENV[DefaultAccountAppKernel::ENV], $_SERVER[DefaultAccountAppKernel::ENV]);

        parent::tearDown();
    }

    public function testTheAccountIsCreatedAndSignedIn(): void
    {
        $this->client->request('GET', '/protected');
        $this->assertResponseIsSuccessful();

        $account = $this->getOnlyAccount();
        $this->assertSame('jane', $account->getUsername());
        $this->assertSame('jane@account.invalid', $account->getEmail());
        $this->assertContains(RoleHelper::ROLE_ADMIN, $account->getRoles());
        $this->assertNull($account->getPassword());
        $this->assertInstanceOf(DefaultAccountToken::class, $this->getToken());

        $this->assertSame(['default_account'], $this->getSignInMethods());
    }

    public function testTheSessionIsKeptFromAPageToTheNext(): void
    {
        $this->client->request('GET', '/protected');
        $this->client->request('GET', '/protected');
        $this->client->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $this->getSignInMethods());
        $this->getOnlyAccount();
    }

    public function testAnotherVisitorIsTheSameAccount(): void
    {
        $this->client->request('GET', '/protected');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/protected');

        $this->assertResponseIsSuccessful();
        $this->getOnlyAccount();
    }

    public function testASessionAlreadyOpenIsLeftAlone(): void
    {
        $john = $this->createAccount('john');
        $this->client->loginUser($john);

        $this->client->request('GET', '/protected');

        $this->assertResponseIsSuccessful();
        $this->assertSame('john@example.com', $this->getToken()?->getUserIdentifier());
        $this->assertNotInstanceOf(DefaultAccountToken::class, $this->getToken());
        $this->getOnlyAccount();
    }

    public function testSigningInAsAnotherAccountReplacesIt(): void
    {
        $this->client->request('GET', '/protected');
        $this->createAccount('john');

        $this->client->request(
            'POST',
            '/_forms/submit/form-login_form',
            ['login_form' => ['identifier' => 'john', 'password' => 'secret', '_token' => 'csrf-token']],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost']
        );
        $this->client->request('GET', '/protected');

        $this->assertResponseIsSuccessful();
        $this->assertSame('john@example.com', $this->getToken()?->getUserIdentifier());
        $this->assertSame(['default_account', 'password'], $this->getSignInMethods());
    }

    public function testAnExistingAccountIsTakenAsItIs(): void
    {
        $this->createAccount('jane');

        $this->client->request('GET', '/protected');

        $this->assertResponseIsSuccessful();
        $account = $this->getOnlyAccount();
        $this->assertSame('jane@example.com', $account->getEmail());
        $this->assertNotContains(RoleHelper::ROLE_ADMIN, $account->getRoles());
    }

    public function testRenamedItIsStillTheSameAccount(): void
    {
        $this->client->request('GET', '/protected');
        $this->getOnlyAccount()->setUsername('janet');
        $this->entityManager->flush();
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/protected');

        $this->assertResponseIsSuccessful();
        $this->assertSame('janet', $this->getOnlyAccount()->getUsername());
    }

    public function testADisabledAccountIsNotSignedIn(): void
    {
        $this->createAccount('jane')->setEnabled(false);
        $this->entityManager->flush();

        $this->client->request('GET', '/public');
        $this->assertResponseIsSuccessful();

        $this->client->request('GET', '/protected');
        $this->assertResponseRedirects();
        $this->assertSame([], $this->getSignInMethods());
    }

    public function testTheAccountAnotherRequestJustCreatedIsTaken(): void
    {
        // The other request, between the search and the insertion of this one.
        $listener = new class () {
            public function prePersist(PrePersistEventArgs $event): void
            {
                $manager = $event->getObjectManager();
                $manager->getEventManager()->removeEventListener(Events::prePersist, $this);

                $other = (new User())->setEmail('jane@account.invalid')->setUsername('jane')->setEnabled(true);
                $persister = $manager->getUnitOfWork()->getEntityPersister(User::class);
                $manager->getUnitOfWork()->persist($other);
                $manager->getUnitOfWork()->computeChangeSets();
                $persister->addInsert($other);
                $persister->executeInserts();
            }
        };
        $this->entityManager->getEventManager()->addEventListener(Events::prePersist, $listener);

        $account = self::getContainer()->get(DefaultAccountService::class)->getAccount();

        $this->assertSame('jane', $account->getUsername());
        $this->assertCount(1, self::getContainer()->get('doctrine')->getRepository(User::class)->findAll());
    }

    public function testWithoutAUsernameNobodyIsSignedIn(): void
    {
        foreach ([null, '', ' '] as $username) {
            self::ensureKernelShutdown();
            $this->start($username);

            $this->client->request('GET', '/protected');

            $this->assertResponseRedirects();
            $this->assertSame(0, $this->entityManager->getRepository(User::class)->count());
        }
    }

    /**
     * The application, started with that value in its environment.
     */
    protected function start(?string $username): void
    {
        unset($_ENV[DefaultAccountAppKernel::ENV]);
        if ($username !== null) {
            $_ENV[DefaultAccountAppKernel::ENV] = $username;
        }

        $this->events = [];
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->entityManager = $this->createDatabaseSchema();

        self::getContainer()->get('event_dispatcher')->addListener(
            SecurityEvent::class,
            fn (SecurityEvent $event) => $this->events[] = $event
        );
    }

    protected function createAccount(string $username): User
    {
        $account = (new User())
            ->setEmail($username . '@example.com')
            ->setUsername($username)
            ->setPassword('secret')
            ->setEnabled(true)
            ->setEmailTwoFactorEnabled(false);
        $this->entityManager->persist($account);
        $this->entityManager->flush();

        return $account;
    }

    protected function getOnlyAccount(): User
    {
        $accounts = $this->entityManager->getRepository(User::class)->findAll();
        $this->assertCount(1, $accounts);

        return $accounts[0];
    }

    /**
     * @return list<string|null>
     */
    protected function getSignInMethods(): array
    {
        return array_values(array_map(
            static fn (SecurityEvent $event) => $event->method,
            array_filter($this->events, static fn (SecurityEvent $event) => $event->type->value === 'login.succeeded')
        ));
    }

    protected function getToken(): ?TokenInterface
    {
        return self::getContainer()->get('security.token_storage')->getToken();
    }
}
