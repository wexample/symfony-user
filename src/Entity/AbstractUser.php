<?php

namespace Wexample\SymfonyUser\Entity;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Scheb\TwoFactorBundle\Model\BackupCodeInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface as TotpTwoFactorInterface;
use Scheb\TwoFactorBundle\Model\TrustedDeviceInterface;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Wexample\SymfonyHelpers\Entity\AbstractEntity;
use Wexample\SymfonyHelpers\Entity\Interfaces\UserEntityInterface;
use Wexample\SymfonyHelpers\Entity\Traits\HasDateCreatedTrait;
use Wexample\SymfonyHelpers\Helper\RoleHelper;
use Wexample\SymfonyMail\Interface\MailRecipientInterface;
use Wexample\SymfonyTranslations\Entity\Traits\HasLocaleTrait;
use Wexample\SymfonyTranslations\Interface\HasLocaleInterface;

/**
 * The security part of a user account. Business fields (name, profile,
 * memberships…) belong to the application's own User class extending this one.
 *
 * Not a mapped superclass, like AbstractEntity above it: Doctrine maps these
 * columns straight into the concrete entity.
 */
abstract class AbstractUser extends AbstractEntity implements
    UserEntityInterface,
    UserInterface,
    PasswordAuthenticatedUserInterface,
    EquatableInterface,
    TrustedDeviceInterface,
    TotpTwoFactorInterface,
    BackupCodeInterface,
    HasLocaleInterface,
    MailRecipientInterface
{
    use HasDateCreatedTrait;
    // The account's language, for what reaches it outside a request of its
    // own: its mails. Set by the application, or by RememberLocaleSubscriber.
    use HasLocaleTrait;

    // 3 to 30 letters, digits, dashes or underscores, its case kept as typed:
    // two usernames differing by case alone are one, at login as when taken.
    public const string USERNAME_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{1,28}[A-Za-z0-9]$/';

    /**
     * The domain of an address that stands for none, reserved for never
     * existing (RFC 2606): no mail leaves for it.
     */
    public const string PLACEHOLDER_EMAIL_DOMAIN = 'account.invalid';

    #[ORM\Column(type: Types::STRING, length: 180, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 180)]
    protected ?string $email = null;

    #[ORM\Column(type: Types::STRING, length: 30, unique: true, nullable: true)]
    #[Assert\Regex(pattern: self::USERNAME_PATTERN)]
    protected ?string $username = null;

    /**
     * Null for an account that only signs in through magic links.
     */
    #[ORM\Column(type: Types::STRING, nullable: true)]
    protected ?string $password = null;

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    protected array $roles = [];

    /**
     * False until the account is activated.
     */
    #[ORM\Column(type: Types::BOOLEAN)]
    protected bool $enabled = false;

    /**
     * Set by an administrator to ban the account.
     */
    #[ORM\Column(type: Types::BOOLEAN)]
    protected bool $locked = false;

    /**
     * What an account nobody signs in to is called — an agent, a script —;
     * null for a person's. It stands wherever a user does, an author, an
     * addressee, and is left out of the lists of people.
     */
    #[ORM\Column(type: Types::STRING, nullable: true)]
    protected ?string $automatedName = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    protected ?DateTimeImmutable $dateLastLogin = null;

    /**
     * A password its holder did not choose: one an administrator set, one a
     * fixture or an import wrote. PasswordChangeGate holds the account on the
     * page where it chooses its own, and PasswordUpdaterService clears it
     * there.
     */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    protected bool $passwordChangeRequired = false;

    /**
     * Asks a code sent by email after the password, on a device not trusted yet.
     */
    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    protected bool $emailTwoFactorEnabled = true;

    /**
     * Part of the signature of every trusted device cookie: raising it
     * revokes them all.
     */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    protected int $trustedTokenVersion = 0;

    /**
     * The secret of the authenticator app, encrypted by TotpSecretCipherService:
     * a leaked database gives no code away.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    protected ?string $totpSecretEncrypted = null;

    /**
     * Decrypted on load by TotpSecretSubscriber, never stored.
     */
    protected ?string $totpSecret = null;

    /**
     * Hashes of the unused backup codes.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    protected array $backupCodes = [];

    public function __construct()
    {
        parent::__construct();

        $this->setDateCreatedNow();
    }

    public function getUserIdentifier(): string
    {
        return (string) $this->email;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = mb_strtolower(trim($email));

        return $this;
    }

    public function getUsername(): ?string
    {
        return $this->username;
    }

    public function setUsername(?string $username): static
    {
        $this->username = $username === null ? null : trim($username);

        return $this;
    }

    /**
     * What the account is called where it is shown — its menu, a list of
     * members —: its username, else its address. An account that holds a
     * name says it instead (UserWithNameTrait), an automated one its own.
     */
    public function getDisplayName(bool $short = false): string
    {
        return $this->getAutomatedName() ?? $this->getUsername() ?? $this->getUserIdentifier();
    }

    /**
     * What stands for the account where a face would: the first letter of
     * its display name — « jane » J. An account that holds a name gives the
     * first letters of both (UserWithNameTrait).
     */
    public function getInitials(): string
    {
        return mb_strtoupper(mb_substr($this->getDisplayName(), 0, 1));
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    /**
     * Takes a hash, never a plain password.
     */
    public function setPassword(?string $password): static
    {
        $this->password = $password;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return array_values(array_unique([...$this->roles, RoleHelper::ROLE_USER]));
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        // ROLE_USER is implied by getRoles(), storing it would only add noise.
        $this->roles = array_values(array_unique(array_diff($roles, [RoleHelper::ROLE_USER])));

        return $this;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): static
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function isLocked(): bool
    {
        return $this->locked;
    }

    public function setLocked(bool $locked): static
    {
        $this->locked = $locked;

        return $this;
    }

    public function isAutomated(): bool
    {
        return $this->automatedName !== null;
    }

    public function getAutomatedName(): ?string
    {
        return $this->automatedName;
    }

    /**
     * An account is made automated by AbstractUserRepository::createAutomated();
     * the setter follows what it stands for, renamed.
     */
    public function setAutomatedName(?string $automatedName): static
    {
        $this->automatedName = $automatedName;

        return $this;
    }

    public function getDateLastLogin(): ?DateTimeImmutable
    {
        return $this->dateLastLogin;
    }

    public function setDateLastLogin(?DateTimeInterface $dateLastLogin): static
    {
        $this->dateLastLogin = $dateLastLogin === null
            ? null
            : DateTimeImmutable::createFromInterface($dateLastLogin);

        return $this;
    }

    public function isPasswordChangeRequired(): bool
    {
        return $this->passwordChangeRequired;
    }

    /**
     * PasswordUpdaterService keeps it in step with every password it writes;
     * the setter is for an application creating an account with a password of
     * its own — a fixture, an import — which its holder has to replace.
     */
    public function setPasswordChangeRequired(bool $passwordChangeRequired): static
    {
        $this->passwordChangeRequired = $passwordChangeRequired;

        return $this;
    }

    public function isEmailTwoFactorEnabled(): bool
    {
        return $this->emailTwoFactorEnabled;
    }

    public function setEmailTwoFactorEnabled(bool $emailTwoFactorEnabled): static
    {
        $this->emailTwoFactorEnabled = $emailTwoFactorEnabled;

        return $this;
    }

    public function getTrustedTokenVersion(): int
    {
        return $this->trustedTokenVersion;
    }

    /**
     * Every device trusted so far asks for a code again at its next login.
     */
    public function revokeTrustedDevices(): static
    {
        ++$this->trustedTokenVersion;

        return $this;
    }

    public function isTotpAuthenticationEnabled(): bool
    {
        return $this->totpSecret !== null;
    }

    public function getTotpAuthenticationUsername(): ?string
    {
        return $this->getUserIdentifier();
    }

    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        return $this->totpSecret === null
            ? null
            : new TotpConfiguration($this->totpSecret, TotpConfiguration::ALGORITHM_SHA1, 30, 6);
    }

    public function getTotpSecretEncrypted(): ?string
    {
        return $this->totpSecretEncrypted;
    }

    /**
     * Only for TotpService and TotpSecretSubscriber, which keep the two in step.
     */
    public function setTotpSecret(?string $secret, ?string $encryptedSecret): static
    {
        $this->totpSecret = $secret;
        $this->totpSecretEncrypted = $encryptedSecret;

        return $this;
    }

    /**
     * @param list<string> $codes the plain codes, shown once to the user
     */
    public function setBackupCodes(array $codes): static
    {
        $this->backupCodes = array_values(array_map(self::hashBackupCode(...), $codes));

        return $this;
    }

    public function countBackupCodes(): int
    {
        return count($this->backupCodes);
    }

    public function isBackupCode(string $code): bool
    {
        return in_array(self::hashBackupCode($code), $this->backupCodes, true);
    }

    public function invalidateBackupCode(string $code): void
    {
        $this->backupCodes = array_values(array_diff($this->backupCodes, [self::hashBackupCode($code)]));
    }

    /**
     * The codes are random and long: a plain hash is enough, and needs no key
     * the entity could not reach.
     */
    private static function hashBackupCode(string $code): string
    {
        return hash('sha256', strtolower(preg_replace('/[^a-z0-9]/i', '', $code)));
    }

    /**
     * Decides whether the user stored in session is still the one in database.
     * Roles are left out on purpose: changing a role must not log the user out.
     */
    public function isEqualTo(UserInterface $user): bool
    {
        return $user instanceof self
            && $this->getId()->equals($user->getId())
            && $this->password === $user->getPassword()
            && $this->enabled === $user->isEnabled()
            && $this->locked === $user->isLocked();
    }

    #[\Deprecated]
    public function eraseCredentials(): void
    {
    }
}
