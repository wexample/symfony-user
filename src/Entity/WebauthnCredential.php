<?php

namespace Wexample\SymfonyUser\Entity;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;
use Webauthn\CredentialRecord;
use Webauthn\TrustPath\EmptyTrustPath;
use Wexample\SymfonyHelpers\Entity\AbstractEntity;
use Wexample\SymfonyUser\Repository\WebauthnCredentialRepository;

/**
 * A device an account proves itself with at sign-in — a fingerprint, a face,
 * a security key —, registered through WebAuthn: the public half of a key
 * the device keeps, and the count of signatures it made, which only grows.
 *
 * The user is kept by id, not by relation, as TermsAcceptance does: it works
 * with any user class. The binary fields are stored base64url-encoded.
 */
#[ORM\Entity(repositoryClass: WebauthnCredentialRepository::class)]
#[ORM\Table(name: 'user_webauthn_credential')]
#[ORM\Index(name: 'user_webauthn_credential_user', columns: ['user_id'])]
#[ORM\UniqueConstraint(name: 'user_webauthn_credential_credential', columns: ['credential_id'])]
class WebauthnCredential extends AbstractEntity
{
    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $userId;

    /** What the device calls the key, base64url. */
    #[ORM\Column(type: Types::STRING, length: 1400)]
    private string $credentialId;

    /** The COSE public key, base64url. */
    #[ORM\Column(type: Types::TEXT)]
    private string $publicKey;

    /** The user handle the key was made for, base64url. */
    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $userHandle;

    #[ORM\Column(type: Types::BIGINT)]
    private string $counter;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSON)]
    private array $transports;

    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $aaguid;

    #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
    private ?bool $backupEligible;

    #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
    private ?bool $backupStatus;

    #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
    private ?bool $uvInitialized;

    /** What its holder sees it as: the browser and system it was added from. */
    #[ORM\Column(type: Types::STRING, length: 120)]
    private string $name;

    /** UTC. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    /** UTC. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeImmutable $lastUsedAt = null;

    public function __construct(AbstractUser $user, CredentialRecord $record, string $name)
    {
        parent::__construct();

        $this->userId = $user->getId();
        $this->credentialId = self::encode($record->publicKeyCredentialId);
        $this->publicKey = self::encode($record->credentialPublicKey);
        $this->userHandle = self::encode($record->userHandle);
        $this->transports = array_values($record->transports);
        $this->aaguid = $record->aaguid;
        $this->name = mb_substr($name, 0, 120);
        $this->createdAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $this->update($record, false);
    }

    /**
     * What a sign-in left of the record: its counter, its backup state, and
     * when it was last used.
     */
    public function update(CredentialRecord $record, bool $used = true): void
    {
        $this->counter = (string) $record->counter;
        $this->backupEligible = $record->backupEligible;
        $this->backupStatus = $record->backupStatus;
        $this->uvInitialized = $record->uvInitialized;

        if ($used) {
            $this->lastUsedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }
    }

    /**
     * The record webauthn-lib checks a signature against. Only attestation
     * `none` is asked for: there is no trust path to keep.
     */
    public function toRecord(): CredentialRecord
    {
        return CredentialRecord::create(
            publicKeyCredentialId: self::decode($this->credentialId),
            type: 'public-key',
            transports: $this->transports,
            attestationType: 'none',
            trustPath: EmptyTrustPath::create(),
            aaguid: $this->aaguid,
            credentialPublicKey: self::decode($this->publicKey),
            userHandle: self::decode($this->userHandle),
            counter: (int) $this->counter,
            backupEligible: $this->backupEligible,
            backupStatus: $this->backupStatus,
            uvInitialized: $this->uvInitialized,
        );
    }

    public static function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function decode(string $encoded): string
    {
        return (string) base64_decode(strtr($encoded, '-_', '+/'), true);
    }

    public function getUserId(): Uuid
    {
        return $this->userId;
    }

    public function getCredentialId(): string
    {
        return $this->credentialId;
    }

    /**
     * @return list<string>
     */
    public function getTransports(): array
    {
        return $this->transports;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): ?DateTimeImmutable
    {
        return $this->lastUsedAt;
    }
}
