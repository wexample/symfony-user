<?php

namespace Wexample\SymfonyUser\Controller;

use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Throwable;
use Wexample\SymfonyUser\Entity\AbstractUser;
use Wexample\SymfonyUser\Routing\UserRoute;
use Wexample\SymfonyUser\Service\WebauthnService;

/**
 * What the pages' scripts call to add a device and to sign in with one
 * (`two_factor.webauthn`): absent where the application allows none.
 *
 * Adding needs no form token: the answer is the device signing a challenge
 * the session holds, over the origin it was asked from — another site cannot
 * forge it. Removing is a page's form, and carries one.
 */
#[Route(options: UserRoute::OPTIONS_NOINDEX)]
final class WebauthnController extends AbstractController
{
    final public const string CSRF_TOKEN_ID = 'webauthn-remove';

    /**
     * What the browser asks the device to make a key with.
     */
    #[Route(path: '/account/authenticator/devices/options', name: UserRoute::WEBAUTHN_CREATION_OPTIONS, methods: [Request::METHOD_POST])]
    public function creationOptions(WebauthnService $webauthn): Response
    {
        return new JsonResponse($webauthn->createCreationOptions($this->getSignedInUser($webauthn)), json: true);
    }

    /**
     * The device's answer: added, then where the page goes — the backup codes
     * when the first device handed them out.
     */
    #[Route(path: '/account/authenticator/devices', name: UserRoute::WEBAUTHN_REGISTER, methods: [Request::METHOD_POST])]
    public function register(Request $request, WebauthnService $webauthn): Response
    {
        $user = $this->getSignedInUser($webauthn);

        try {
            $codes = $webauthn->register($user, $request->getContent());
        } catch (Throwable) {
            return new JsonResponse(['ok' => false], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse([
            'ok' => true,
            'url' => $this->generateUrl($codes ? UserRoute::TOTP_BACKUP_CODES : UserRoute::TOTP),
        ]);
    }

    #[Route(path: '/account/authenticator/devices/{credentialId}/remove', name: UserRoute::WEBAUTHN_REMOVE, methods: [Request::METHOD_POST])]
    public function remove(string $credentialId, Request $request, WebauthnService $webauthn): Response
    {
        $user = $this->getSignedInUser($webauthn);

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
            $webauthn->remove($user, $credentialId);
        }

        return $this->redirectToRoute(UserRoute::TOTP);
    }

    /**
     * What the browser asks a device to sign, for a password waiting for its
     * second factor: under `/login/2fa`, which the application's
     * `access_control` opens to such a sign-in.
     */
    #[Route(path: '/login/2fa/webauthn/options', name: UserRoute::WEBAUTHN_REQUEST_OPTIONS, methods: [Request::METHOD_POST])]
    public function requestOptions(TokenStorageInterface $tokenStorage, WebauthnService $webauthn): Response
    {
        $token = $tokenStorage->getToken();
        $user = $token instanceof TwoFactorTokenInterface ? $token->getUser() : null;

        if (! $webauthn->isEnabled() || ! $user instanceof AbstractUser) {
            throw new NotFoundHttpException();
        }

        return new JsonResponse($webauthn->createRequestOptions($user), json: true);
    }

    private function getSignedInUser(WebauthnService $webauthn): AbstractUser
    {
        if (! $webauthn->isEnabled()) {
            throw new NotFoundHttpException();
        }

        $user = $this->getUser();

        if (! $user instanceof AbstractUser) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
