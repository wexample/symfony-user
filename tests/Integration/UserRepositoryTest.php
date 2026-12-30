<?php

namespace Wexample\SymfonyUser\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Uid\Uuid;
use Wexample\SymfonyUser\Security\UserChecker;
use Wexample\SymfonyUser\Service\AccountDirectoryService;
use Wexample\SymfonyUser\Tests\Fixtures\App\Entity\User;
use Wexample\SymfonyUser\Tests\Fixtures\App\Repository\UserRepository;
use Wexample\SymfonyUser\Tests\Traits\DatabaseTestTrait;

class UserRepositoryTest extends KernelTestCase
{
    use DatabaseTestTrait;

    private EntityManagerInterface $entityManager;

    private UserRepository $repository;

    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = $this->createDatabaseSchema();
        $this->repository = self::getContainer()->get(UserRepository::class);

        $this->user = (new User())
            ->setEmail('jane@example.com')
            ->setUsername('jane')
            ->setPassword('secret');

        $this->entityManager->persist($this->user);
        $this->entityManager->flush();
    }

    public function testFindsByEmailWhateverTheCase(): void
    {
        $this->assertSame($this->user, $this->repository->findOneByUserIdentifier(' Jane@Example.com '));
    }

    public function testFindsByUsername(): void
    {
        $this->assertSame($this->user, $this->repository->findOneByUserIdentifier('JANE'));
    }

    public function testUnknownOrEmptyIdentifierFindsNobody(): void
    {
        $this->assertNull($this->repository->findOneByUserIdentifier('john@example.com'));
        $this->assertNull($this->repository->findOneByUserIdentifier('john'));
        $this->assertNull($this->repository->findOneByUserIdentifier('  '));
    }

    public function testSecurityProviderLoadsByEmailOrUsername(): void
    {
        $provider = self::getContainer()->get('security.user.provider.concrete.users');

        $this->assertSame($this->user, $provider->loadUserByIdentifier('jane'));
        $this->assertSame($this->user, $provider->loadUserByIdentifier('jane@example.com'));

        $this->expectException(UserNotFoundException::class);
        $provider->loadUserByIdentifier('john');
    }

    public function testEveryColumnIsStored(): void
    {
        $this->user->setRoles(['ROLE_ADMIN'])->setEnabled(true)->setLocked(true)->setDateLastLogin(new \DateTimeImmutable());
        $this->entityManager->flush();
        $this->entityManager->clear();

        $stored = $this->repository->findOneByUserIdentifier('jane');
        $this->assertSame(['ROLE_ADMIN', 'ROLE_USER'], $stored->getRoles());
        $this->assertTrue($stored->isEnabled());
        $this->assertTrue($stored->isLocked());
        $this->assertNotNull($stored->getDateLastLogin());
        $this->assertEquals(
            $this->user->getDateCreated()->format('Y-m-d H:i:s'),
            $stored->getDateCreated()->format('Y-m-d H:i:s')
        );
    }

    public function testRolesMatchWholeElementsOnly(): void
    {
        $admin = (new User())->setEmail('admin@example.com')->setRoles(['ROLE_ADMIN']);
        $superAdmin = (new User())->setEmail('super@example.com')->setRoles(['ROLE_SUPER_ADMIN']);
        $wildcard = (new User())->setEmail('wildcard@example.com')->setRoles(['ROLExADMIN']);
        foreach ([$admin, $superAdmin, $wildcard] as $user) {
            $this->entityManager->persist($user);
        }
        $this->entityManager->flush();

        $this->assertSame([$admin], $this->repository->findByRoles(['ROLE_ADMIN']));
        $this->assertCount(2, $this->repository->findByRoles(['ROLE_ADMIN', 'ROLE_SUPER_ADMIN']));
        $this->assertCount(4, $this->repository->findByRoles(['ROLE_USER']));
        $this->assertSame([], $this->repository->findByRoles([]));
    }

    public function testAnAutomatedAccountIsAUserButNoneOfThePeople(): void
    {
        $id = Uuid::v7();
        $robot = $this->repository->createAutomated('Proofreader', $id)->setRoles(['ROLE_ADMIN']);
        // Two may be called the same.
        $this->entityManager->persist($robot);
        $this->entityManager->persist($this->repository->createAutomated('Proofreader'));
        $this->entityManager->flush();
        $this->entityManager->clear();

        $stored = $this->repository->find($id);
        $this->assertTrue($stored->isAutomated());
        $this->assertSame('Proofreader', $stored->getDisplayName());
        $this->assertSame('P', $stored->getInitials());

        $directory = self::getContainer()->get(AccountDirectoryService::class);
        $people = array_map(static fn (User $user) => $user->getUsername(), $directory->createQuery()->getQuery()->getResult());
        $this->assertSame(['jane'], $people);
        $this->assertCount(1, $this->repository->findByRoles(['ROLE_USER']));
        $this->assertSame([], $this->repository->findByRoles(['ROLE_ADMIN']));
    }

    public function testNobodySignsInToAnAutomatedAccount(): void
    {
        // Enabled by mistake, it is refused all the same.
        $robot = $this->repository->createAutomated('Proofreader')->setEnabled(true);
        $this->entityManager->persist($robot);
        $this->entityManager->flush();

        $this->assertNull(self::getContainer()->get(AccountDirectoryService::class)->findActive($robot->getEmail()));

        $this->expectException(CustomUserMessageAccountStatusException::class);
        (new UserChecker())->checkPostAuth($robot);
    }

    public function testUpgradePasswordIsStored(): void
    {
        $this->repository->upgradePassword($this->user, 'rehashed');
        $this->entityManager->clear();

        $this->assertSame('rehashed', $this->repository->findOneByUserIdentifier('jane')->getPassword());
    }
}
