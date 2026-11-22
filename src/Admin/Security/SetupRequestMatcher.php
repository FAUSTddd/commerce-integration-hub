<?php

declare(strict_types=1);
namespace App\Admin\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
final readonly class SetupRequestMatcher implements RequestMatcherInterface
{
    public function __construct(private AdminAuthPolicy $policy) {}
    public function matches(Request $request): bool
    {
        return $request->getPathInfo() === '/admin' && $request->getMethod() === 'GET' && $this->policy->mode() === 'setup';
    }
}
