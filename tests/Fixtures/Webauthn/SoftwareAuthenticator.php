<?php

namespace Wexample\SymfonyUser\Tests\Fixtures\Webauthn;

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use OpenSSLAsymmetricKey;

/**
 * A device as a browser would hand its answers over: an EC P-256 key it
 * keeps, a signature counter that grows, and the JSON `PublicKeyCredential`
 * of `navigator.credentials.create()` and `.get()`. No attestation, as the
 * package asks for none.
 */
class SoftwareAuthenticator
{
    private OpenSSLAsymmetricKey $key;

    public readonly string $credentialId;

    private int $counter = 0;

    private string $userHandle = '';

    /**
     * $credentialId given, it plays another device under that id: a key of
     * its own, which the server never saw.
     */
    public function __construct(?string $credentialId = null, private readonly string $origin = 'http://localhost')
    {
        $this->key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $this->credentialId = $credentialId ?? random_bytes(16);
    }

    /**
     * The answer to creation $options — what the server sent, decoded.
     */
    public function create(array $options): string
    {
        $this->userHandle = self::decode($options['user']['id']);
        $clientData = $this->clientData('webauthn.create', $options['challenge']);

        $details = openssl_pkey_get_details($this->key)['ec'];
        $publicKey = MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($details['x'], 32, "\0", STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($details['y'], 32, "\0", STR_PAD_LEFT)));

        // User present, user verified, attested credential data.
        $authData = hash('sha256', $options['rp']['id'], true)
            . chr(0x45)
            . pack('N', $this->counter)
            . str_repeat("\0", 16)
            . pack('n', strlen($this->credentialId))
            . $this->credentialId
            . $publicKey;

        $attestation = MapObject::create()
            ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
            ->add(TextStringObject::create('attStmt'), MapObject::create())
            ->add(TextStringObject::create('authData'), ByteStringObject::create($authData));

        return $this->credential([
            'clientDataJSON' => self::encode($clientData),
            'attestationObject' => self::encode((string) $attestation),
            'transports' => ['internal'],
        ]);
    }

    /**
     * The answer to request $options, signed: what a fingerprint unlocks.
     * $rpId differs from the options' to play a key of another site.
     */
    public function get(array $options, ?string $rpId = null): string
    {
        ++$this->counter;
        $clientData = $this->clientData('webauthn.get', $options['challenge']);
        $authData = hash('sha256', $rpId ?? $options['rpId'], true) . chr(0x05) . pack('N', $this->counter);
        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->credential([
            'clientDataJSON' => self::encode($clientData),
            'authenticatorData' => self::encode($authData),
            'signature' => self::encode($signature),
            'userHandle' => self::encode($this->userHandle),
        ]);
    }

    /**
     * Played again, as a cloned device would: the counter goes back.
     */
    public function rewind(): void
    {
        $this->counter = 0;
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false]);
    }

    private function credential(array $response): string
    {
        return json_encode([
            'id' => self::encode($this->credentialId),
            'rawId' => self::encode($this->credentialId),
            'type' => 'public-key',
            'response' => $response,
        ]);
    }

    public static function encode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function decode(string $encoded): string
    {
        return base64_decode(strtr($encoded, '-_', '+/'));
    }
}
