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
     * An account nobody signs in to — an agent's, a script's —, under the
     * name it is shown by: no username, since two may be called the same, no
     * password, never enabled. Not persisted, as any entity just created.
     *
     * @param Uuid|null $id the identity of what it stands for, when the two are one
     */
    public function createAutomated(string $name, ?Uuid $id = null): AbstractUser
    {
        $class = $this->getClassName();
        $user = new $class();

        if ($id) {
            $user->setId($id);
        }

        return $user
            ->setEmail($user->getId() . '@' . AbstractUser::PLACEHOLDER_EMAIL_DOMAIN)
            ->setEmailTwoFactorEnabled(false)
            ->setAutomatedName($name);
    }

    /**
     * The accounts of people, the automated ones left out.
     */
    public function queryPeople(): QueryBuilder
    {
        return $this->createQueryBuilder('user')->where('user.automatedName IS NULL');
    }

    /**
     * The people holding one of $roles. A role only matches itself: ROLE_ADMIN
     * does not match ROLE_SUPER_ADMIN, so pass
     * ReversedRoleHierarchyService::getParentRoles() to include the roles above.
     *
     * @param list<string> $roles
     */
    public function queryByRoles(
        array $roles,
        ?QueryBuilder $builder = null
    ): QueryBuilder {
        $builder ??= $this->queryPeople();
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
