<?php

namespace Wexample\SymfonyUser\Repository;

use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Security\User\UserLoaderInterface;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Uid\Uuid;
use Wexample\SymfonyHelpers\Helper\RoleHelper;
use Wexample\SymfonyHelpers\Repository\AbstractRepository;
use Wexample\SymfonyUser\Entity\AbstractUser;

abstract class AbstractUserRepository extends AbstractRepository implements
    UserLoaderInterface,
    PasswordUpgraderInterface
{
    public function loadUserByIdentifier(string $identifier): ?AbstractUser
    {
        return $this->findOneByUserIdentifier($identifier);
    }

    /**
     * The identifier typed at login: an email, or a username, whatever its
     * case — a username keeps the case it was given, and is matched without.
     */
    public function findOneByUserIdentifier(string $identifier): ?AbstractUser
    {
        $identifier = mb_strtolower(trim($identifier));

        if ($identifier === '') {
            return null;
        }

        // A username cannot hold "@", so the two lookups never overlap.
        if (str_contains($identifier, '@')) {
            return $this->findOneBy(['email' => $identifier]);
        }

        return $this->createQueryBuilder('user')
            ->where('LOWER(user.username) = :username')
            ->setParameter('username', $identifier)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * An account under a username, nobody signing in to it: no password,
     * disabled, an address that receives nothing. What an agent or a script
     * is a user by. Not persisted, as any entity just created.
     *
     * @param Uuid|null $id the identity of what it stands for, when the two are one
     */
    public function createWithUsername(string $username, ?Uuid $id = null): AbstractUser
    {
        $class = $this->getClassName();
        $user = new $class();

        if ($id) {
            $user->setId($id);
        }

        return $user
            ->setEmail($user->getId() . '@' . AbstractUser::PLACEHOLDER_EMAIL_DOMAIN)
            ->setEmailTwoFactorEnabled(false)
            ->setUsername($username);
    }

    /**
     * A name as a username nobody has: `Assistant`, then `Assistant-2`. Read
     * from the database: an account given one is flushed before the next asks.
     */
    public function findFreeUsername(string $name): string
    {
        // Room left for the number, within the 30 characters of a username.
        $base = trim(substr((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $name), 0, 26), '-_');

        if (strlen($base) < 3) {
            $base = trim('user-' . $base, '-');
        }

        $username = $base;

        for ($number = 2; $this->findOneByUserIdentifier($username); ++$number) {
            $username = $base . '-' . $number;
        }

        return $username;
    }

    /**
     * The users holding one of $roles. A role only matches itself: ROLE_ADMIN
     * does not match ROLE_SUPER_ADMIN, so pass
     * ReversedRoleHierarchyService::getParentRoles() to include the roles above.
     *
     * @param list<string> $roles
     */
    public function queryByRoles(
        array $roles,
        ?QueryBuilder $builder = null
    ): QueryBuilder {
        $builder ??= $this->createQueryBuilder('user');
        $alias = $builder->getRootAliases()[0];

        // Never stored, always held.
        if (in_array(RoleHelper::ROLE_USER, $roles, true)) {
            return $builder;
        }

        $conditions = $builder->expr()->orX();

        foreach (array_values($roles) as $index => $role) {
            // Matched with its JSON quotes, so the whole element and nothing
            // else. CONCAT turns the JSON column into text for every platform.
            $conditions->add(sprintf("CONCAT(%s.roles, '') LIKE :role_%d ESCAPE '!'", $alias, $index));
            $builder->setParameter(
                'role_' . $index,
                '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], json_encode($role)) . '%'
            );
        }

        return $builder->andWhere($conditions->count() ? $conditions : '1 = 0');
    }

    /**
     * @param list<string> $roles
     *
     * @return list<AbstractUser>
     */
    public function findByRoles(array $roles): array
    {
        return $this->queryByRoles($roles)->getQuery()->getResult();
    }

    /**
     * Rehashes the password when the hasher configuration has changed.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (! $user instanceof AbstractUser) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->flush();
    }
}
