<?php

namespace Wexample\SymfonyUser\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Wexample\SymfonyUser\Entity\AbstractUser;
use Wexample\SymfonyUser\Routing\UserRoute;
use Wexample\SymfonyUser\Service\TotpService;
use Wexample\SymfonyUser\Service\TwoFactorPolicyService;

/**
 * New backup codes for the second factor of the signed-in user — the app,
 * or the devices —, shown once on the page that follows.
 *
 * Asked by a page's form, which carries a token: posted from another site,
 * the codes the holder kept would stop working without them knowing.
 */
#[Route(options: UserRoute::OPTIONS_NOINDEX)]
#[IsGranted('IS_AUTHENTICATED')]
final class TotpBackupCodesController extends AbstractController
{
    final public const string CSRF_TOKEN_ID = 'totp-regenerate';

    #[Route(path: '/account/authenticator/backup-codes/regenerate', name: UserRoute::TOTP_REGENERATE, methods: [Request::METHOD_POST])]
    public function regenerate(Request $request, TotpService $totpService, TwoFactorPolicyService $policy): Response
    {
        $user = $this->getUser();

        if (! $user instanceof AbstractUser) {
            throw $this->createAccessDeniedException();
        }

        if (! $this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
            return $this->redirectToRoute(UserRoute::TOTP);
        }

        if ($user->isTotpAuthenticationEnabled() || $policy->hasDevices($user)) {
            $totpService->regenerateBackupCodes($user);

            return $this->redirectToRoute(UserRoute::TOTP_BACKUP_CODES);
        }

        return $this->redirectToRoute(UserRoute::TOTP);
    }
}
