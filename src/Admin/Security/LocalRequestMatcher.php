<?php

declare(strict_types=1);
namespace App\Admin\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
final readonly class LocalRequestMatcher implements RequestMatcherInterface
{
    public function __construct(private AdminAuthPolicy $policy) {}
    public function matches(Request $request): bool
    {
        return (bool) preg_match('{^/admin(?:/|$)}', rawurldecode($request->getPathInfo())) && $this->policy->mode() === 'local-open';
    }
}
