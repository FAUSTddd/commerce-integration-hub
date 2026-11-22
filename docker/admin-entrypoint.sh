#!/bin/sh
set -eu
# Validate effective Symfony/Dotenv configuration before starting the web process.
php -r '
require "vendor/autoload.php";
(new Symfony\Component\Dotenv\Dotenv())->bootEnv(".env");
$read = static fn (string $key, string $default = ""): string => (string) ($_SERVER[$key] ?? $_ENV[$key] ?? $default);
(new App\Admin\Security\AdminAuthPolicy($read("ADMIN_USER"), $read("ADMIN_PASSWORD_HASH"), $read("ADMIN_AUTH_MODE", "protected"), $read("APP_ENV", "prod")))->mode();
'
exec docker-php-entrypoint "$@"
