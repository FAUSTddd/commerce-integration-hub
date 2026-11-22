<?php

declare(strict_types=1);
namespace App\Admin\Security;
use Symfony\Component\HttpFoundation\{Request, Response};
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\{Passport, SelfValidatingPassport};
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
final class LocalAdminAuthenticator extends AbstractAuthenticator
{
    public function supports(Request $request): bool { return true; }
    public function authenticate(Request $request): Passport
    {
        return new SelfValidatingPassport(new UserBadge('local-admin', static fn () => new InMemoryUser('local-admin', null, ['ROLE_ADMIN'])));
    }
    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response { return null; }
    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response { return new Response('', 403); }
}
