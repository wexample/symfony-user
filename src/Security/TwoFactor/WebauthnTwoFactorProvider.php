<?php

namespace Wexample\SymfonyUser\Security\TwoFactor;

use LogicException;
use Scheb\TwoFactorBundle\Security\TwoFactor\AuthenticationContextInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\TwoFactorFormRendererInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\TwoFactorProviderInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Wexample\SymfonyUser\Entity\AbstractUser;
use Wexample\SymfonyUser\Service\WebauthnService;

/**
 * A device as the second factor, plugged into scheb/2fa-bundle under the
 * `webauthn` name: asked of every account that added one, as the app is of
 * every account that set it up. The "code" the form carries is the device's
 * signature, as JSON, which the page's script fills in.
 */
class WebauthnTwoFactorProvider implements TwoFactorProviderInterface, TwoFactorFormRendererInterface
{
    public const string NAME = 'webauthn';

    public function __construct(
        private readonly WebauthnService $webauthn,
    ) {
    }

    public function beginAuthentication(AuthenticationContextInterface $context): bool
    {
        $user = $context->getUser();

        return $user instanceof AbstractUser && $this->webauthn->hasCredentials($user);
    }

    public function prepareAuthentication(object $user): void
    {
    }

    public function validateAuthenticationCode(object $user, string $authenticationCode): bool
    {
        return $user instanceof AbstractUser && $this->webauthn->verify($user, $authenticationCode);
    }

    public function getFormRenderer(): TwoFactorFormRendererInterface
    {
        return $this;
    }

    /**
     * The form lives on TwoFactorController, the `auth_form_path` of the
     * firewall: scheb never renders it itself.
     */
    public function renderForm(Request $request, array $templateVars): Response
    {
        throw new LogicException('Point the auth_form_path of the firewall to user_security_two_factor.');
    }
}
