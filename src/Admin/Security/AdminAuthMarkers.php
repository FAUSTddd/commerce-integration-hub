<?php

declare(strict_types=1);

namespace App\Admin\Security;

/** Filesystem capability source; replace only through test-container wiring. */
class AdminAuthMarkers
{
    public function authenticationRequired(): bool
    {
        // Any object at the deny path must fail closed, including a directory.
        return file_exists('/run/commerce-hub/admin-auth-required') || is_link('/run/commerce-hub/admin-auth-required');
    }

    public function localOpenAllowed(): bool
    {
        return is_file('/run/commerce-hub/local-admin-open');
    }
}
