<?php

namespace Wexample\SymfonyUser\Tests\Fixtures\App;

/**
 * The strict policy with devices allowed (`two_factor.webauthn`): a device
 * stands as a second factor of its own, beside the app.
 */
class WebauthnAppKernel extends StrictAppKernel
{
    protected function getConfigFiles(): array
    {
        return [
            ...parent::getConfigFiles(),
            __DIR__ . '/config/webauthn.yaml',
        ];
    }
}
