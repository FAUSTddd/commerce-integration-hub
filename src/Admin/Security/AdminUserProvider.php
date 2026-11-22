<?php

declare(strict_types=1);
namespace App\Admin\Security;
use Symfony\Component\Security\Core\User\{UserProviderInterface, UserInterface, InMemoryUser};
use Symfony\Component\Security\Core\Exception\{UserNotFoundException, UnsupportedUserException};
/** @implements UserProviderInterface<InMemoryUser> */
final readonly class AdminUserProvider implements UserProviderInterface
{
    public function __construct(private AdminAuthPolicy $policy) {}
    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        if ($this->policy->mode() !== 'protected' || !hash_equals($this->policy->user, $identifier)) {
            throw new UserNotFoundException();
        }
        return new InMemoryUser($this->policy->user, $this->policy->hash, ['ROLE_ADMIN']);
    }
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof InMemoryUser) { throw new UnsupportedUserException(); }
        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }
    public function supportsClass(string $class): bool { return $class === InMemoryUser::class; }
}
