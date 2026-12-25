<?php

namespace Wexample\SymfonyUser\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Wexample\SymfonyUser\Interface\MemberInterface;
use Wexample\SymfonyUser\Interface\MembershipGroupInterface;

/**
 * Records belonging to groups, kept to the groups of the signed-in member.
 *
 * Written at each query rather than as a Doctrine filter: a global filter is
 * invisible where the query is read, and one `disable()` forgotten opens every
 * group to everyone. The role of `memberships.oversee_role` reads them all.
 */
class MembershipScopeService
{
    public function __construct(
        private readonly MembershipService $membershipService,
        private readonly Security $security,
        #[Autowire(param: 'wexample_symfony_user.memberships.oversee_role')]
        private readonly ?string $overseeRole = null,
    ) {
    }

    /**
     * The signed-in account holds `memberships.oversee_role`: no group is
     * closed to it.
     */
    public function oversees(): bool
    {
        return $this->overseeRole !== null && $this->security->isGranted($this->overseeRole);
    }

    /**
     * Keeps the rows whose group, at $groupPath (`note.team`), is one of
     * $groups, all of the class the path leads to. No group matches nothing —
     * never everything. $withUngrouped keeps too the rows of no group, shared
     * by every group: a catalog some groups add their own entries to.
     *
     * @param list<MembershipGroupInterface> $groups
     */
    public function restrict(QueryBuilder $queryBuilder, string $groupPath, array $groups, bool $withUngrouped = false): QueryBuilder
    {
        $ungrouped = sprintf('%s IS NULL', $groupPath);

        if (! $groups) {
            return $queryBuilder->andWhere($withUngrouped ? $ungrouped : '1 = 0');
        }

        $parameter = 'membership_scope_' . count($queryBuilder->getParameters());
        [$ids, $type] = $this->getDatabaseIds($queryBuilder->getEntityManager(), $groups);
        $grouped = sprintf('%s IN (:%s)', $groupPath, $parameter);

        return $queryBuilder
            ->andWhere($withUngrouped ? $queryBuilder->expr()->orX($ungrouped, $grouped) : $grouped)
            ->setParameter($parameter, $ids, $type);
    }

    /**
     * Keeps the rows of the groups where the signed-in member holds $grant —
     * every group of theirs with no grant asked. Nobody signed in, or someone
     * who is no member, sees nothing; the overseeing role sees every row.
     */
    public function restrictToCurrentMember(QueryBuilder $queryBuilder, string $groupPath, ?string $grant = null, bool $withUngrouped = false): QueryBuilder
    {
        if ($this->oversees()) {
            return $queryBuilder;
        }

        $groups = $this->getCurrentGroups($grant);

        // The member's groups come of every kind together, and two classes
        // may share an id: only those the path leads to are compared.
        if ($class = $this->getGroupClass($queryBuilder, $groupPath)) {
            $groups = array_values(array_filter($groups, static fn (MembershipGroupInterface $group) => $group instanceof $class));
        }

        return $this->restrict($queryBuilder, $groupPath, $groups, $withUngrouped);
    }

    /**
     * @return list<MembershipGroupInterface>
     */
    public function getCurrentGroups(?string $grant = null): array
    {
        $member = $this->security->getUser();

        return $member instanceof MemberInterface
            ? $this->membershipService->getGroups($member, $grant)
            : [];
    }

    /**
     * Fails with a 404 where the signed-in member does not hold $grant in
     * $group: a 403 would tell an outsider that the record exists. The
     * overseeing role is in every group's scope.
     *
     * @throws NotFoundHttpException
     */
    public function assertInScope(?MembershipGroupInterface $group, ?string $grant = null): void
    {
        if ($group && $this->oversees()) {
            return;
        }

        $member = $this->security->getUser();

        if (! $group || ! $member instanceof MemberInterface || ! $this->membershipService->isMember($member, $group, $grant)) {
            throw new NotFoundHttpException();
        }
    }

    /**
     * The class $groupPath leads to, read from the query: `note.team` from
     * the alias of a root or of a join, or such an alias alone. Null where
     * the query does not tell.
     *
     * @return class-string|null
     */
    private function getGroupClass(QueryBuilder $queryBuilder, string $groupPath): ?string
    {
        $entityManager = $queryBuilder->getEntityManager();
        $classes = array_combine($queryBuilder->getRootAliases(), $queryBuilder->getRootEntities());

        $resolve = static function (string $path) use ($entityManager, &$classes): ?string {
            [$alias, $association] = explode('.', $path, 2) + [1 => null];

            // No association: an alias, or the class a join names.
            if ($association === null) {
                return $classes[$alias] ?? (class_exists($alias) ? $alias : null);
            }

            $metadata = isset($classes[$alias]) ? $entityManager->getClassMetadata($classes[$alias]) : null;

            return $metadata?->hasAssociation($association) ? $metadata->getAssociationTargetClass($association) : null;
        };

        foreach ($queryBuilder->getDQLPart('join') as $joins) {
            foreach ($joins as $join) {
                $classes[$join->getAlias()] = $resolve($join->getJoin());
            }
        }

        return $resolve($groupPath);
    }

    /**
     * The ids as the database stores them: Doctrine binds a list of entities
     * by their id objects, which a binary uuid column never matches.
     *
     * @param list<MembershipGroupInterface> $groups
     *
     * @return array{list<mixed>, ArrayParameterType}
     */
    private function getDatabaseIds(EntityManagerInterface $entityManager, array $groups): array
    {
        $metadata = $entityManager->getClassMetadata($groups[0]::class);
        $type = Type::getType($metadata->getTypeOfField($metadata->getSingleIdentifierFieldName()));
        $platform = $entityManager->getConnection()->getDatabasePlatform();

        return [
            array_map(static fn (MembershipGroupInterface $group) => $type->convertToDatabaseValue($group->getId(), $platform), $groups),
            match ($type->getBindingType()) {
                ParameterType::BINARY, ParameterType::LARGE_OBJECT => ArrayParameterType::BINARY,
                ParameterType::INTEGER => ArrayParameterType::INTEGER,
                default => ArrayParameterType::STRING,
            },
        ];
    }
}
