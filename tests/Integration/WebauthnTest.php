<?php

namespace Wexample\SymfonyUser\Tests\Integration;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Wexample\SymfonyUser\Controller\WebauthnController;
use Wexample\SymfonyUser\Entity\WebauthnCredential;
use Wexample\SymfonyUser\Tests\Fixtures\App\Entity\User;
use Wexample\SymfonyUser\Tests\Fixtures\App\WebauthnAppKernel;
use Wexample\SymfonyUser\Tests\Fixtures\Webauthn\SoftwareAuthenticator;
use Wexample\SymfonyUser\Tests\Traits\DatabaseTestTrait;

/**
 * `two_factor.webauthn` under the strict policy: a device is added by
 * proving it, then signs every sign-in in place of the email code; it stands
 * for the app an administrator must have.
 */
class WebauthnTest extends WebTestCase
{
    use DatabaseTestTrait;

    private KernelBrowser $client;

    private EntityManagerInterface $entityManager;

    protected static function getKernelClass(): string
    {
        return WebauthnAppKernel::class;
    }

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->entityManager = $this->createDatabaseSchema();
        self::getContainer()->get('cache.rate_limiter')->clear();
        self::getContainer()->get('cache.app')->clear();

        $this->createUser('jane');
        $this->createUser('admin')->setRoles(['ROLE_ADMIN']);
        $this->entityManager->flush();
    }

    public function testADeviceAddedSignsInPlaceOfTheEmailCode(): void
    {
        $this->signInByEmail('jane');
        $device = new SoftwareAuthenticator();

        $this->assertSame('/account/authenticator/backup-codes', $this->addDevice($device)['url']);
        $this->assertSame(10, $this->findUser('jane')->countBackupCodes());
        $this->assertCount(1, $this->findDevices('jane'));
        $this->assertSame('Firefox on Linux', $this->findDevices('jane')[0]->getName());

        $this->client->request('GET', '/logout');
        $this->login('jane');
        $this->assertEmailCount(0);

        $this->client->request('GET', '/protected');
        $this->assertResponseRedirects('/login/2fa');

        $this->assertTrue($this->submitCode($device->get($this->requestOptions()))['ok']);
        $this->client->request('GET', '/protected');
        $this->assertResponseIsSuccessful();
        $this->assertNotNull($this->findDevices('jane')[0]->getLastUsedAt());
    }

    public function testAForgedOrReplayedSignatureIsRefused(): void
    {
        $this->signInByEmail('jane');
        $device = new SoftwareAuthenticator();
        $this->addDevice($device);
        $this->client->request('GET', '/logout');

        // Another device under the same id: its signature does not match.
        $this->login('jane');
        $impostor = new SoftwareAuthenticator($device->credentialId);
        $impostor->create(['user' => ['id' => SoftwareAuthenticator::encode($this->findUser('jane')->getId()->toBinary())], 'challenge' => 'x', 'rp' => ['id' => 'localhost']]);
        $this->assertFalse($this->submitCode($impostor->get($this->requestOptions()))['ok']);

        // A key made for another site.
        $this->assertFalse($this->submitCode($device->get($this->requestOptions(), 'evil.example'))['ok']);

        // The right one, then the same counter again: a cloned device.
        $this->assertTrue($this->submitCode($device->get($this->requestOptions()))['ok']);
        $this->client->request('GET', '/logout');
        $this->login('jane');
        $device->rewind();
        $this->assertFalse($this->submitCode($device->get($this->requestOptions()))['ok']);
    }

    public function testADeviceStandsForTheAppAnAdministratorMustHave(): void
    {
        $this->signInByEmail('admin');
        $this->client->request('GET', '/protected');
        $this->assertResponseRedirects('/account/authenticator');

        $device = new SoftwareAuthenticator();
        $this->addDevice($device);

        $this->client->request('GET', '/protected');
        $this->assertResponseIsSuccessful();

        // The last one of a role that must have one stays.
        $this->remove('admin', $device->credentialId);
        $this->assertCount(1, $this->findDevices('admin'));

        $second = new SoftwareAuthenticator();
        $this->addDevice($second);
        $this->remove('admin', $device->credentialId);
        $this->assertCount(1, $this->findDevices('admin'));
    }

    public function testRemovingTheLastDeviceTakesItsBackupCodes(): void
    {
        $this->signInByEmail('jane');
        $device = new SoftwareAuthenticator();
        $this->addDevice($device);

        $this->remove('jane', $device->credentialId);

        $this->assertCount(0, $this->findDevices('jane'));
        $this->assertSame(0, $this->findUser('jane')->countBackupCodes());
    }

    public function testAnAnswerToNoChallengeIsRefused(): void
    {
        $this->signInByEmail('jane');
        $device = new SoftwareAuthenticator();
        $options = $this->creationOptions();
        $answer = $device->create($options);

        $this->post('/account/authenticator/devices', $answer);
        $this->assertResponseIsSuccessful();

        // The challenge served once.
        $this->post('/account/authenticator/devices', $answer);
        $this->assertResponseStatusCodeSame(400);
        $this->assertCount(1, $this->findDevices('jane'));
    }

    /**
     * The password, then the email code: in, as an account without a device.
     */
    private function signInByEmail(string $username): void
    {
        $this->login($username);
        preg_match('#<strong>(\d{6})</strong>#', (string) $this->getMailerMessage()->getHtmlBody(), $matches);
        $this->assertTrue($this->submitCode($matches[1])['ok']);
    }

    private function addDevice(SoftwareAuthenticator $device): array
    {
        $this->post('/account/authenticator/devices', $device->create($this->creationOptions()));
        $this->assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    private function creationOptions(): array
    {
        $this->post('/account/authenticator/devices/options');
        $this->assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    private function requestOptions(): array
    {
        $this->post('/login/2fa/webauthn/options');
        $this->assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true);
    }

    /**
     * Posted as the page's form does, with the token it draws, read in the
     * session of the visitor.
     */
    private function remove(string $username, string $credentialId): void
    {
        $request = new Request();
        $request->setSession($this->client->getRequest()->getSession());
        $requestStack = self::getContainer()->get('request_stack');
        $requestStack->push($request);
        $token = self::getContainer()->get('security.csrf.token_manager')->getToken(WebauthnController::CSRF_TOKEN_ID)->getValue();
        $requestStack->pop();
        $request->getSession()->save();

        $this->client->request('POST', '/account/authenticator/devices/' . WebauthnCredential::encode($credentialId) . '/remove', ['_token' => $token]);
        $this->assertResponseRedirects('/account/authenticator');
    }

    private function post(string $path, string $body = ''): void
    {
        $this->client->request('POST', $path, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
        ], $body);
    }

    private function createUser(string $username): User
    {
        $user = (new User())
            ->setEmail($username . '@example.com')
            ->setUsername($username)
            ->setPassword('secret')
            ->setEnabled(true);
        $this->entityManager->persist($user);

        return $user;
    }

    private function findUser(string $username): User
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(User::class)->findOneBy(['username' => $username]);
    }

    /**
     * @return list<WebauthnCredential>
     */
    private function findDevices(string $username): array
    {
        return $this->entityManager->getRepository(WebauthnCredential::class)->findBy(['userId' => $this->findUser($username)->getId()]);
    }

    private function login(string $username): array
    {
        return $this->postForm('form-login_form', 'login_form', ['identifier' => $username, 'password' => 'secret']);
    }

    private function submitCode(string $code): array
    {
        return $this->postForm('form-two_factor_code_form', 'two_factor_code_form', ['code' => $code]);
    }

    private function postForm(string $name, string $formName, array $data): array
    {
        $this->client->request(
            'POST',
            '/_forms/submit/' . $name,
            [$formName => $data + ['_token' => 'csrf-token']],
            [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost']
        );

        return json_decode($this->client->getResponse()->getContent(), true);
    }
}
