<?php

namespace Wexample\SymfonyUser\Service;

use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\Encoder\JsonEncode;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\AttestationStatement\NoneAttestationStatementSupport;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;
use Wexample\SymfonyHelpers\Attribute\WorkerSafe;
use Wexample\SymfonyUser\Entity\AbstractUser;
use Wexample\SymfonyUser\Entity\WebauthnCredential;
use Wexample\SymfonyUser\Enum\SecurityEventType;
use Wexample\SymfonyUser\Helper\UserAgentHelper;
use Wexample\SymfonyUser\Repository\WebauthnCredentialRepository;

/**
 * Devices as a second factor, through WebAuthn (`two_factor.webauthn`): a
 * fingerprint, a face, a security key. As with the authenticator app, adding
 * one is proving it — the device signs a challenge the server made, kept in
 * session until the answer comes —, and signing in is the same proof again.
 *
 * The relying party is the host of the request: a key made on one host is
 * never asked on another. Only attestation `none` is asked for: the device
 * is trusted for the key it holds, not for its make.
 */
class WebauthnService
{
    private const string SESSION_CREATION = 'wexample_user_webauthn_creation';
    private const string SESSION_REQUEST = 'wexample_user_webauthn_request';

    private const int TIMEOUT = 60000;

    #[WorkerSafe('The serializer webauthn-lib builds, the same for every request.')]
    private ?SerializerInterface $serializer = null;

    public function __construct(
        private readonly WebauthnCredentialRepository $repository,
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
        private readonly SecurityJournalService $journal,
        private readonly TotpService $totpService,
        private readonly TwoFactorPolicyService $policy,
        #[Autowire(param: 'wexample_symfony_user.two_factor.webauthn')]
        private readonly bool $enabled = false,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function hasCredentials(AbstractUser $user): bool
    {
        return $this->enabled && $this->repository->countByUser($user) > 0;
    }

    /**
     * @return list<WebauthnCredential>
     */
    public function getCredentials(AbstractUser $user): array
    {
        return $this->enabled ? $this->repository->findByUser($user) : [];
    }

    /**
     * What the browser asks the device to make a key with, as JSON. The
     * devices already added are excluded: the same one is not added twice.
     */
    public function createCreationOptions(AbstractUser $user): string
    {
        $request = $this->getRequest();
        $options = PublicKeyCredentialCreationOptions::create(
            rp: PublicKeyCredentialRpEntity::create($request->getHost(), $request->getHost()),
            user: PublicKeyCredentialUserEntity::create(
                $user->getUserIdentifier(),
                $user->getId()->toBinary(),
                method_exists($user, 'getDisplayName') ? (string) $user->getDisplayName() : $user->getUserIdentifier(),
            ),
            challenge: random_bytes(32),
            pubKeyCredParams: [
                PublicKeyCredentialParameters::createPk(-7),
                PublicKeyCredentialParameters::createPk(-257),
            ],
            authenticatorSelection: AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_PREFERRED,
            ),
            attestation: PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            excludeCredentials: $this->getDescriptors($user),
            timeout: self::TIMEOUT,
        );

        return $this->keep(self::SESSION_CREATION, $options);
    }

    /**
     * Adds the device whose answer is $json, when it signed the challenge of
     * createCreationOptions(). Named after the browser it was added from.
     * The first device of an account without backup codes hands them out,
     * as setting the app up does: losing the device is not losing the account.
     *
     * @return bool whether backup codes were handed out, to be shown
     */
    public function register(AbstractUser $user, string $json): bool
    {
        $request = $this->getRequest();
        /** @var PublicKeyCredentialCreationOptions $options */
        $options = $this->pull(self::SESSION_CREATION, PublicKeyCredentialCreationOptions::class);

        if (! $options || $options->user->id !== $user->getId()->toBinary()) {
            throw new LogicException('No device addition is waiting for this account.');
        }

        $credential = $this->getSerializer()->deserialize($json, PublicKeyCredential::class, 'json');

        if (! $credential->response instanceof AuthenticatorAttestationResponse) {
            throw new LogicException('The answer is not the one of a new key.');
        }

        $record = AuthenticatorAttestationResponseValidator::create($this->getCeremonies()->creationCeremony())
            ->check($credential->response, $options, $request->getHost());

        $this->entityManager->persist(new WebauthnCredential(
            $user,
            $record,
            UserAgentHelper::describe($request->headers->get('User-Agent'))
        ));
        $this->entityManager->flush();
        $this->journal->record(SecurityEventType::ACCOUNT_WEBAUTHN_ADDED, $user);

        if ($user->countBackupCodes() > 0) {
            return false;
        }

        $this->totpService->regenerateBackupCodes($user);

        return true;
    }

    /**
     * Whether $user may remove a device: not the last second factor of its
     * own of a role that must have one.
     */
    public function canRemove(AbstractUser $user): bool
    {
        return ! $this->policy->requiresApp($user)
            || $user->isTotpAuthenticationEnabled()
            || $this->repository->countByUser($user) > 1;
    }

    public function remove(AbstractUser $user, string $credentialId): bool
    {
        $credential = $this->repository->findOneByUserAndCredentialId($user, $credentialId);

        if (! $credential || ! $this->canRemove($user)) {
            return false;
        }

        $this->entityManager->remove($credential);
        $this->entityManager->flush();

        // The backup codes stood in for the devices: gone with the last one,
        // unless the app still uses them.
        if (! $user->isTotpAuthenticationEnabled() && ! $this->repository->countByUser($user)) {
            $user->setBackupCodes([]);
            $this->entityManager->flush();
        }

        $this->journal->record(SecurityEventType::ACCOUNT_WEBAUTHN_REMOVED, $user, extra: ['name' => $credential->getName()]);

        return true;
    }

    /**
     * What the browser asks a device of $user to sign at sign-in, as JSON.
     */
    public function createRequestOptions(AbstractUser $user): string
    {
        $options = PublicKeyCredentialRequestOptions::create(
            challenge: random_bytes(32),
            rpId: $this->getRequest()->getHost(),
            allowCredentials: $this->getDescriptors($user),
            userVerification: PublicKeyCredentialRequestOptions::USER_VERIFICATION_REQUIREMENT_REQUIRED,
            timeout: self::TIMEOUT,
        );

        return $this->keep(self::SESSION_REQUEST, $options);
    }

    /**
     * Whether $json is a device of $user signing the challenge of
     * createRequestOptions(). The challenge serves once, right or wrong.
     */
    public function verify(AbstractUser $user, string $json): bool
    {
        /** @var PublicKeyCredentialRequestOptions|null $options */
        $options = $this->pull(self::SESSION_REQUEST, PublicKeyCredentialRequestOptions::class);

        if (! $options || ! $this->enabled) {
            return false;
        }

        try {
            $credential = $this->getSerializer()->deserialize($json, PublicKeyCredential::class, 'json');

            if (! $credential->response instanceof AuthenticatorAssertionResponse) {
                return false;
            }

            $stored = $this->repository->findOneByUserAndCredentialId($user, WebauthnCredential::encode($credential->rawId));

            if (! $stored) {
                return false;
            }

            $record = AuthenticatorAssertionResponseValidator::create($this->getCeremonies()->requestCeremony())
                ->check($stored->toRecord(), $credential->response, $options, $this->getRequest()->getHost(), $user->getId()->toBinary());
        } catch (Throwable) {
            // A forged answer, a counter gone back, a key of another site:
            // the code is wrong, nothing more is said.
            return false;
        }

        $stored->update($record);
        $this->entityManager->flush();

        return true;
    }

    /**
     * @return list<PublicKeyCredentialDescriptor>
     */
    private function getDescriptors(AbstractUser $user): array
    {
        return array_map(
            static fn (WebauthnCredential $credential) => PublicKeyCredentialDescriptor::create(
                PublicKeyCredentialDescriptor::CREDENTIAL_TYPE_PUBLIC_KEY,
                WebauthnCredential::decode($credential->getCredentialId()),
                $credential->getTransports(),
            ),
            $this->repository->findByUser($user)
        );
    }

    /**
     * Kept in session as the JSON the browser receives: the answer is checked
     * against the very options it answers.
     */
    private function keep(string $key, object $options): string
    {
        $json = $this->getSerializer()->serialize($options, 'json', [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
            JsonEncode::OPTIONS => JSON_THROW_ON_ERROR,
        ]);
        $this->getRequest()->getSession()->set($key, $json);

        return $json;
    }

    private function pull(string $key, string $class): ?object
    {
        $session = $this->getRequest()->getSession();
        $json = $session->get($key);
        $session->remove($key);

        return is_string($json) ? $this->getSerializer()->deserialize($json, $class, 'json') : null;
    }

    /**
     * Plain http is let through for `localhost` alone: browsers ask https of
     * every other host.
     */
    private function getCeremonies(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory();
        $factory->setSecuredRelyingPartyId(['localhost']);

        return $factory;
    }

    private function getSerializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(
            new AttestationStatementSupportManager([new NoneAttestationStatementSupport()])
        ))->create();
    }

    private function getRequest(): Request
    {
        return $this->requestStack->getCurrentRequest()
            ?? throw new LogicException('WebAuthn ceremonies happen within a request.');
    }
}
