<?php

declare(strict_types=1);

namespace App\Admin\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class AdminAuthPolicy
{
    public function __construct(
        #[Autowire(env: 'default:admin_auth_empty:ADMIN_USER')] public string $user,
        #[Autowire(env: 'default:admin_auth_empty:ADMIN_PASSWORD_HASH')] public string $hash,
        #[Autowire(env: 'default:admin_auth_default_mode:ADMIN_AUTH_MODE')] private string $configuredMode,
        #[Autowire(param: 'kernel.environment')] private string $environment,
        private AdminAuthMarkers $markers = new AdminAuthMarkers(),
    ) {
    }

    public function mode(): string
    {
        if (!in_array($this->configuredMode, ['protected', 'local-open'], true)) {
            throw new \LogicException('Invalid ADMIN_AUTH_MODE.');
        }
        if ($this->markers->authenticationRequired() && ($this->configuredMode !== 'protected' || $this->user === '' || $this->hash === '')) {
            throw new \LogicException('This deployment requires protected admin authentication and both credentials.');
        }
        if ($this->configuredMode === 'local-open' && (!$this->markers->localOpenAllowed() || !in_array($this->environment, ['dev', 'test'], true))) {
            throw new \LogicException('Local admin mode is forbidden outside development.');
        }
        if (($this->user === '') !== ($this->hash === '')) {
            throw new \LogicException('Set both ADMIN_USER and ADMIN_PASSWORD_HASH, or neither.');
        }
        if ($this->hash !== '' && password_get_info($this->hash)['algo'] === null) {
            throw new \LogicException('ADMIN_PASSWORD_HASH must be a supported password hash.');
        }
        if ($this->user !== '') {
            return 'protected';
        }

        return $this->configuredMode === 'local-open' ? 'local-open' : 'setup';
    }
}
