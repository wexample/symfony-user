<?php

namespace Wexample\SymfonyUser\Security\Authenticator;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Wexample\SymfonyUser\Security\Token\DefaultAccountToken;
use Wexample\SymfonyUser\Service\DefaultAccountService;

/**
 * Signs whoever comes without a session in as the default account. It takes
 * both to be on: being listed in the firewall's `custom_authenticators`, and a
 * `default_account.username`. Listed last, it leaves the other ways in their
 * turn; a session already open, whoever's it is, is left alone.
 */
class DefaultAccountAuthenticator extends AbstractAuthenticator
{
    public function __construct(
        private readonly DefaultAccountService $defaultAccount,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    /**
     * Null rather than true: on a lazy firewall, a page that asks nothing of
     * the user opens no session. The firewall asks again once it has read the
     * session, which is when a token already there is seen.
     */
    public function supports(Request $request): ?bool
    {
        return $this->defaultAccount->isEnabled() && null === $this->tokenStorage->getToken() ? null : false;
    }

    public function authenticate(Request $request): Passport
    {
        return new SelfValidatingPassport(
            new UserBadge($this->defaultAccount->getUsername(), fn () => $this->defaultAccount->getAccount())
        );
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        return new DefaultAccountToken($passport->getUser(), $firewallName, $passport->getUser()->getRoles());
    }

    /**
     * The request goes on to the page it asked for.
     */
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    /**
     * The account is disabled or locked: the request goes on as a visitor's.
     */
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        return null;
    }
}
