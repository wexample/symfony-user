<?php

namespace Wexample\SymfonyUser\Tests\Fixtures\App;

/**
 * The fixture application whose firewall lists DefaultAccountAuthenticator,
 * its username read from an environment variable.
 */
class DefaultAccountAppKernel extends AppKernel
{
    public const string ENV = 'FIXTURE_DEFAULT_ACCOUNT';

    protected function getConfigFiles(): array
    {
        return [
            ...parent::getConfigFiles(),
            __DIR__ . '/config/default_account.yaml',
        ];
    }
}
