<?php

declare(strict_types=1);

namespace App\Tests\Unit\Admin;

use App\Admin\Security\AdminAuthPolicy;
use App\Admin\Security\AdminAuthMarkers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdminAuthPolicyTest extends TestCase
{
    public function testMissingCredentialsAreClosed(): void
    {
        self::assertSame('setup', (new AdminAuthPolicy('', '', 'protected', 'dev', $this->markers(false, true)))->mode());
    }

    public function testExplicitLocalMode(): void
    {
        self::assertSame('local-open', (new AdminAuthPolicy('', '', 'local-open', 'dev', $this->markers(false, true)))->mode());
    }

    public function testProductionRejectsLocalMode(): void
    {
        $this->expectException(\LogicException::class);
        (new AdminAuthPolicy('', '', 'local-open', 'prod', $this->markers(false, true)))->mode();
    }

    public function testPartialCredentialsFail(): void
    {
        $this->expectException(\LogicException::class);
        (new AdminAuthPolicy('admin', '', 'protected', 'dev', $this->markers(false, true)))->mode();
    }

    public function testInvalidHashFails(): void
    {
        $this->expectException(\LogicException::class);
        (new AdminAuthPolicy('admin', 'invalid', 'protected', 'dev', $this->markers(false, true)))->mode();
    }

    public function testPasswordWithoutUserFails(): void
    {
        $this->expectException(\LogicException::class);
        (new AdminAuthPolicy('', password_hash('test', PASSWORD_BCRYPT), 'protected', 'dev', $this->markers(false, true)))->mode();
    }

    public function testUnknownModeFails(): void
    {
        $this->expectException(\LogicException::class);
        (new AdminAuthPolicy('', '', 'unknown', 'dev', $this->markers(false, true)))->mode();
    }

    public function testCredentialsTakePrecedenceOverLocalMode(): void
    {
        self::assertSame('protected', (new AdminAuthPolicy('admin', password_hash('test', PASSWORD_BCRYPT), 'local-open', 'dev', $this->markers(false, true)))->mode());
    }

    private function markers(bool $required, bool $allowed): AdminAuthMarkers
    {
        $markers = $this->createStub(AdminAuthMarkers::class);
        $markers->method('authenticationRequired')->willReturn($required);
        $markers->method('localOpenAllowed')->willReturn($allowed);
        return $markers;
    }

    /** @return iterable<string, array{bool, bool, string, string, string, string, ?string}> */
    public static function markerStates(): iterable
    {
        $hash = password_hash('test', PASSWORD_BCRYPT, ['cost' => 4]);
        yield 'standalone open' => [false, true, 'local-open', 'dev', '', '', 'local-open'];
        yield 'missing allow marker' => [false, false, 'local-open', 'dev', '', '', null];
        yield 'production rejects allow marker' => [false, true, 'local-open', 'prod', '', '', null];
        yield 'deny overrides allow' => [true, true, 'local-open', 'dev', '', '', null];
        yield 'deny overrides local even with credentials' => [true, true, 'local-open', 'dev', 'admin', $hash, null];
        yield 'deny forbids setup' => [true, false, 'protected', 'dev', '', '', null];
        yield 'deny forbids partial user' => [true, false, 'protected', 'prod', 'admin', '', null];
        yield 'deny forbids partial hash' => [true, false, 'protected', 'prod', '', $hash, null];
        yield 'deny rejects invalid hash' => [true, true, 'protected', 'prod', 'admin', 'invalid', null];
        yield 'deny accepts valid credentials' => [true, false, 'protected', 'prod', 'admin', $hash, 'protected'];
        yield 'deny and allow protected' => [true, true, 'protected', 'dev', 'admin', $hash, 'protected'];
        yield 'direct setup remains supported' => [false, false, 'protected', 'dev', '', '', 'setup'];
    }

    #[DataProvider('markerStates')]
    public function testMarkerStates(bool $required, bool $allowed, string $mode, string $environment, string $user, string $hash, ?string $expected): void
    {
        $policy = new AdminAuthPolicy($user, $hash, $mode, $environment, $this->markers($required, $allowed));
        if ($expected === null) {
            $this->expectException(\LogicException::class);
        }
        self::assertSame($expected, $policy->mode());
    }
}
