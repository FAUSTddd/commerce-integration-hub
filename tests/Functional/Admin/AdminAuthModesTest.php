<?php

declare(strict_types=1);
namespace App\Tests\Functional\Admin;

use App\Admin\Security\AdminAuthMarkers;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/** Real routing/firewall, controller probe avoids database dependencies. */
final class AdminAuthModesTest extends WebTestCase
{
    /** @var array<string, mixed> */
    private array $saved = [];

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->saved as $key => [$server, $env]) {
            if ($server === null) { unset($_SERVER[$key]); } else { $_SERVER[$key] = $server; }
            if ($env === null) { unset($_ENV[$key]); } else { $_ENV[$key] = $env; }
        }
    }

    private function configure(string $mode, bool $credentials): void
    {
        foreach (['ADMIN_AUTH_MODE' => $mode, 'ADMIN_USER' => $credentials ? 'admin' : '', 'ADMIN_PASSWORD_HASH' => $credentials ? password_hash('test', PASSWORD_BCRYPT) : ''] as $key => $value) {
            $this->saved[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null];
            $_SERVER[$key] = $_ENV[$key] = $value;
        }
    }

    /** @return iterable<string, array{string}> */
    public static function routes(): iterable
    {
        foreach (['/admin', '/admin/imports', '/admin/imports/1', '/admin/queues', '/admin/products', '/%61dmin/products', '/admin%2Fproducts', '/admin/api/health'] as $route) {
            yield $route => [$route];
        }
    }

    #[DataProvider('routes')]
    public function testLocalOpenGrantsAdminWithoutBasic(string $path): void
    {
        $this->configure('local-open', false);
        $client = $this->createAdminClient();
        $this->installProbe();
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('ROLE_ADMIN', $client->getResponse()->getContent());
        self::assertFalse($client->getResponse()->headers->has('WWW-Authenticate'));
    }

    #[DataProvider('routes')]
    public function testProtectedRequiresBasic(string $path): void
    {
        $this->configure('protected', true);
        $client = $this->createAdminClient();
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame(401);
        self::assertTrue($client->getResponse()->headers->has('WWW-Authenticate'));
    }

    #[DataProvider('routes')]
    public function testValidBasicGrantsAdmin(string $path): void
    {
        $this->configure('protected', true);
        $client = $this->createAdminClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test']);
        $this->installProbe();
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('ROLE_ADMIN', $client->getResponse()->getContent());
    }

    #[DataProvider('routes')]
    public function testMissingCredentialsNeverExposeControllers(string $path): void
    {
        $this->configure('protected', false);
        $client = $this->createAdminClient();
        $this->installProbe();
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame($path === '/admin' ? 503 : 401);
        self::assertStringNotContainsString('ROLE_ADMIN', $client->getResponse()->getContent());
        if ($path === '/admin') {
            self::assertStringContainsString('Административный доступ не настроен. Задайте ADMIN_USER и ADMIN_PASSWORD_HASH', $client->getResponse()->getContent());
            self::assertFalse($client->getResponse()->headers->has('WWW-Authenticate'));
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function nonSetupRequests(): iterable
    {
        yield 'encoded root' => ['GET', '/%61dmin'];
        yield 'trailing slash' => ['GET', '/admin/'];
        yield 'head' => ['HEAD', '/admin'];
    }

    #[DataProvider('nonSetupRequests')]
    public function testSetupRemainsExactGetAdmin(string $method, string $path): void
    {
        $this->configure('protected', false);
        $client = $this->createAdminClient();
        $client->request($method, $path);
        self::assertResponseStatusCodeSame(401);
        self::assertTrue($client->getResponse()->headers->has('WWW-Authenticate'));
    }

    public function testPostAdminRemainsMethodNotAllowed(): void
    {
        $this->configure('protected', false);
        $client = $this->createAdminClient();
        $client->request('POST', '/admin');
        self::assertResponseStatusCodeSame(405);
    }

    public function testHeadIsNotSetupPage(): void
    {
        $this->configure('protected', false);
        $client = $this->createAdminClient();
        $client->request('HEAD', '/admin');
        self::assertResponseStatusCodeSame(401);
    }

    public function testCmlFirewallIsIndependent(): void
    {
        $this->configure('protected', false);
        $client = $this->createAdminClient();
        $this->installProbe();
        $client->request('GET', '/cml/1c_exchange?type=sale&mode=checkauth');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('NO_ADMIN', $client->getResponse()->getContent());
        self::assertFalse($client->getResponse()->headers->has('WWW-Authenticate'));
    }

    #[DataProvider('routes')]
    public function testInvalidBasicNeverGrantsAdmin(string $path): void
    {
        $this->configure('protected', true);
        $client = $this->createAdminClient([], ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'wrong']);
        $this->installProbe();
        $client->request('GET', $path);
        self::assertResponseStatusCodeSame(401);
        self::assertStringNotContainsString('ROLE_ADMIN', $client->getResponse()->getContent());
    }

    /** @param array<string, mixed> $options
     *  @param array<string, mixed> $server
     */
    private function createAdminClient(array $options = [], array $server = [], bool $required = false, bool $allowed = true): \Symfony\Bundle\FrameworkBundle\KernelBrowser
    {
        $client = static::createClient($options, $server);
        $markers = $this->createStub(AdminAuthMarkers::class);
        $markers->method('authenticationRequired')->willReturn($required);
        $markers->method('localOpenAllowed')->willReturn($allowed);
        static::getContainer()->set(AdminAuthMarkers::class, $markers);
        return $client;
    }

    /** @return iterable<string, array{bool, bool, string, bool}> */
    public static function forbiddenStates(): iterable
    {
        yield 'required overrides local' => [true, true, 'local-open', false];
        yield 'required rejects local even with credentials' => [true, true, 'local-open', true];
        yield 'required forbids setup' => [true, false, 'protected', false];
        yield 'local without permission' => [false, false, 'local-open', false];
    }

    #[DataProvider('forbiddenStates')]
    public function testHttpWithoutWrapperFailsClosed(bool $required, bool $allowed, string $mode, bool $credentials): void
    {
        // KernelBrowser boots PHP directly: docker/admin-entrypoint.sh never runs.
        $this->configure($mode, $credentials);
        $client = $this->createAdminClient(required: $required, allowed: $allowed);
        $client->catchExceptions(false);
        $this->installProbe();
        $this->expectException(\LogicException::class);
        $client->request('GET', '/admin');
    }

    public function testRequiredMarkerAllowsOnlyBasicWithoutWrapper(): void
    {
        $this->configure('protected', true);
        $client = $this->createAdminClient(required: true, allowed: true);
        $this->installProbe();
        $client->disableReboot();
        $client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(401);
        $client->request('GET', '/admin', server: ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'test']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('ROLE_ADMIN', $client->getResponse()->getContent());
    }

    public function testCmlRealAuthenticationAndSessionAreIndependent(): void
    {
        // Deliberately invalid admin state must not affect the real CML controller.
        $this->configure('local-open', false);
        $client = $this->createAdminClient(required: true);
        $client->disableReboot();
        $client->request('GET', '/cml/1c_exchange?type=sale&mode=init');
        self::assertResponseStatusCodeSame(401);
        $client->request('GET', '/cml/1c_exchange?type=sale&mode=checkauth', server: ['PHP_AUTH_USER' => 'wrong', 'PHP_AUTH_PW' => 'wrong']);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('Basic realm="1C Exchange"', $client->getResponse()->headers->get('WWW-Authenticate'));
        $client->request('GET', '/cml/1c_exchange?type=sale&mode=checkauth', server: ['PHP_AUTH_USER' => 'admin', 'PHP_AUTH_PW' => 'secret_cml_password']);
        self::assertResponseStatusCodeSame(200);
        $lines = explode("\n", (string) $client->getResponse()->getContent());
        self::assertSame('success', $lines[0]);
        self::assertNotEmpty($lines[1]);
        self::assertNotEmpty($lines[2]);
        // Subsequent request carries only the session cookie, no Basic credentials.
        $client->request('GET', '/cml/1c_exchange?type=sale&mode=init');
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('file_limit=0', (string) $client->getResponse()->getContent());
        $client->getCookieJar()->clear();
        $client->request('GET', '/cml/1c_exchange?type=sale&mode=init');
        self::assertResponseStatusCodeSame(401);
    }

    private function installProbe(): void
    {
        $container = static::getContainer();
        $checker = $container->get(AuthorizationCheckerInterface::class);
        self::assertInstanceOf(AuthorizationCheckerInterface::class, $checker);
        $container->get('event_dispatcher')->addListener('kernel.controller', static function (ControllerEvent $event) use ($checker): void {
            $event->setController(static fn (): Response => new Response($checker->isGranted('ROLE_ADMIN') ? 'ROLE_ADMIN' : 'NO_ADMIN'));
        }, -256);
    }
}
