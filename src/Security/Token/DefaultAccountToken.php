<?php

namespace Wexample\SymfonyUser\Security\Token;

use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

/**
 * A session opened on the default account. A class of its own, so that
 * scheb, whose `security_tokens` lists the classes it asks a second factor
 * for, asks none: nobody signed in, there is nobody to ask.
 */
class DefaultAccountToken extends PostAuthenticationToken
{
}
