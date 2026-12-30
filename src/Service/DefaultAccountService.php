<?php

namespace Wexample\SymfonyUser\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\Persistence\ManagerRegistry;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Wexample\SymfonyUser\Entity\AbstractUser;

/**
 * The account everybody is when nobody signs in: for an application with a
 * single user, on their own machine. A plain account, created the first time
 * it is needed, so that what the application attaches to a user has one from
 * the first day; given an address and a password, it is an account like any
 * other, and the option can go.
 */
class DefaultAccountService
{
    /**
     * Reserved for never existing (RFC 2606): no mail leaves for it.
     */
    private const string EMAIL_DOMAIN = 'account.invalid';

    /**
     * @param list<string> $roles
     */
    public function __construct(
        private readonly AccountDirectoryService $directory,
        private readonly ManagerRegistry $registry,
        #[Autowire(param: 'wexample_symfony_user.default_account.username')]
        private readonly ?string $username,
        #[Autowire(param: 'wexample_symfony_user.default_account.roles')]
        private readonly array $roles,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->getUsername() !== '';
    }

    public function getUsername(): string
    {
        return trim((string) $this->username);
    }

    /**
     * The default account, whatever its state, created when there is none.
     */
    public function getAccount(): AbstractUser
    {
        return $this->findAccount() ?? $this->createAccount();
    }

    /**
     * By its username, or by the address it was created with: renamed, it is
     * still the same account.
     */
    private function findAccount(): ?AbstractUser
    {
        return $this->directory->findByIdentifier($this->getUsername())
            ?? $this->directory->findByIdentifier($this->getEmail());
    }

    private function createAccount(): AbstractUser
    {
        $username = $this->getUsername();

        if (! preg_match(AbstractUser::USERNAME_PATTERN, $username)) {
            throw new LogicException(sprintf('"%s", set as wexample_symfony_user.default_account.username, is no username: 3 to 30 letters, digits, dashes or underscores.', $username));
        }

        $class = $this->directory->getUserClass();
        $account = (new $class())
            ->setEmail($this->getEmail())
            ->setUsername($username)
            ->setRoles($this->roles)
            ->setEnabled(true)
            // Its address receives nothing: a code sent there would lock out
            // whoever gives the account a password.
            ->setEmailTwoFactorEnabled(false);

        $manager = $this->registry->getManagerForClass($class);

        try {
            $manager->persist($account);
            $manager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            // Two first requests at once: the other one created it.
            $this->registry->resetManager();

            return $this->findAccount() ?? throw $exception;
        }

        return $account;
    }

    private function getEmail(): string
    {
        return $this->getUsername() . '@' . self::EMAIL_DOMAIN;
    }
}
