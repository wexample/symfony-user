<?php

namespace Wexample\SymfonyUser\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Without `two_factor.webauthn`, the devices' endpoints are not there.
 */
class WebauthnOffTest extends WebTestCase
{
    public function testTheEndpointsAnswerNotFound(): void
    {
        $client = static::createClient();

        foreach (['/login/2fa/webauthn/options', '/account/authenticator/devices/options'] as $path) {
            $client->request('POST', $path);
            $this->assertNotSame(200, $client->getResponse()->getStatusCode(), $path);
            $this->assertNotSame('application/json', $client->getResponse()->headers->get('Content-Type'), $path);
        }
    }
}
