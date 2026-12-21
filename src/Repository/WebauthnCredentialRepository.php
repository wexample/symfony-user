<?php

namespace Wexample\SymfonyUser\Repository;

use Wexample\SymfonyHelpers\Repository\AbstractRepository;
use Wexample\SymfonyUser\Entity\AbstractUser;
use Wexample\SymfonyUser\Entity\WebauthnCredential;

/**
 * @method WebauthnCredential|null find($id, $lockMode = null, $lockVersion = null)
 */
class WebauthnCredentialRepository extends AbstractRepository
{
    public static function getEntityClassName(): string
    {
        return WebauthnCredential::class;
    }

    /**
     * The devices of $user, the first added first.
     *
     * @return list<WebauthnCredential>
     */
    public function findByUser(AbstractUser $user): array
    {
        return $this->findBy(['userId' => $user->getId()], ['createdAt' => 'ASC']);
    }

    public function countByUser(AbstractUser $user): int
    {
        return $this->count(['userId' => $user->getId()]);
    }

    public function findOneByUserAndCredentialId(AbstractUser $user, string $credentialId): ?WebauthnCredential
    {
        return $this->findOneBy(['userId' => $user->getId(), 'credentialId' => $credentialId]);
    }
}
