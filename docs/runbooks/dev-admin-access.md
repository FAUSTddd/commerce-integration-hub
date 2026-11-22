# Dev Admin Access on a VDS

This runbook configures the Symfony HTTP Basic Auth account for the development Compose stack. Run commands from the repository root on the VDS. It does not apply to production deployment.

## Authentication modes

The standalone `compose.local.yaml` is only for a developer workstation. Run it alone with `docker compose -f compose.local.yaml up -d --build`, never merge it with VDS/production files. It explicitly selects `ADMIN_AUTH_MODE=local-open`, clears credentials and mounts `/run/commerce-hub/local-admin-open` read-only. The entire `/admin` namespace receives `ROLE_ADMIN` without Basic Auth. Web and PostgreSQL are published only on `127.0.0.1`; the separate project name isolates its volumes and containers. Local users/processes remain within this trust boundary.

Base and production Compose set `ADMIN_AUTH_MODE=protected`, require both credentials, and independently mount `docker/admin-auth-required` at `/run/commerce-hub/admin-auth-required` read-only. This deny marker takes precedence over the local capability: the shared PHP policy permits only explicit protected mode with a valid credential pair. Mixing the local file last therefore fails closed rather than opening admin access, including when the startup wrapper is bypassed. Do not remove the deny mount. `APP_ENV=dev` on a VDS never enables open access. Local-open also requires the capability mount and is rejected in production. Never deploy the local configuration or mount its capability on a VDS; this is an operator-controlled boundary, not protection against a Docker administrator.

Application policy without the deny marker: both absent/empty means setup-only, both nonempty with a valid hash means protected, exactly one nonempty means configuration error. Local-open requires explicit configuration and the mount; credentials take precedence when both are supplied. Invalid mode/hash is an error, never an open fallback. In setup-only mode, only exact `GET /admin` returns `503`, `no-store`, and “Административный доступ не настроен. Задайте ADMIN_USER и ADMIN_PASSWORD_HASH”, without panel data or Basic challenge. `HEAD /admin`, nested UI and API endpoints remain protected. Compose itself refuses to start the protected stack without credentials, so the setup page is a defensive fallback for direct execution without the deny marker. With the deny marker present, missing credentials are a configuration error, not setup-only.

## Required production Compose order

The only supported production file sequence is `-f compose.yaml -f compose.prod.yaml` (base first, production overlay last). Never include `compose.local.yaml`, reverse this order, or append the base file again. The deny marker protects authentication across accidental merges; it does not preserve all production settings. Reversing the order resets `APP_ENV` to `dev`.

Validate the production model from the repository root, using the production environment and secrets supplied by your deployment process:

```sh
docker compose --env-file .env --env-file .env.compose.local -f compose.yaml -f compose.prod.yaml config --quiet
```

This command only validates configuration; it does not deploy services or configure TLS. The regression matrix asserts `APP_ENV=prod`, `APP_DEBUG=0`, protected admin mode and no PostgreSQL host ports for this exact order. Other matrix permutations are negative/security regression cases, not supported production deployment recipes.

## Requirements

- Docker Compose v2, Bash, and a local PHP CLI compatible with the project's installed Composer dependencies (`vendor/autoload.php`). This lets you generate the hash before starting the stack.
- A trusted SSH host key fingerprint, verified using the VDS provider's trusted console before connecting.
- An admin password entered through a trusted terminal that does not record input.

The base `compose.yaml` requires `ADMIN_USER` and `ADMIN_PASSWORD_HASH` through Compose interpolation. Symfony uses the `auto` password hasher. The standalone local `compose.local.yaml` is for a developer workstation only; it explicitly enables local-open mode and binds web and PostgreSQL to loopback. Do not deploy it to a VDS. VDS and production remain protected regardless of `APP_ENV=dev`; both credentials are mandatory. Keep the plaintext password out of command arguments, shell history, logs, chat, and source control.

## Create the Local Compose Environment File

The commands below read the password without echo and pass it to PHP on standard input. PHP uses the same Symfony `auto` algorithm as the admin account. The script creates `.env.compose.local` with mode `600` and refuses to overwrite an existing file.

```bash
(
  set +x
  set -euo pipefail
  umask 077
  read -r -p 'Admin username: ' admin_user
  [[ $admin_user =~ ^[A-Za-z0-9_.@-]+$ ]] || { echo 'Invalid username format' >&2; exit 1; }
  read -r -s -p 'Admin password: ' admin_password
  printf '\n'
  [[ -n $admin_password ]] || { echo 'Password must not be empty' >&2; exit 1; }

  admin_hash=$(printf '%s' "$admin_password" | php -r '
    require "vendor/autoload.php";
    $password = stream_get_contents(STDIN);
    $factory = new Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory([
        "admin" => ["algorithm" => "auto"],
    ]);
    echo $factory->getPasswordHasher("admin")->hash($password);
  ')
  unset admin_password
  [[ -n $admin_hash && $admin_hash != *"'"* && $admin_hash != *$'\n'* ]] || { echo 'Hash generation failed' >&2; exit 1; }

  env_tmp=$(mktemp ./.env.compose.local.XXXXXXXX)
  trap 'rm -f -- "$env_tmp"' EXIT
  chmod 600 "$env_tmp"
  printf "ADMIN_USER='%s'\nADMIN_PASSWORD_HASH='%s'\n" "$admin_user" "$admin_hash" > "$env_tmp"
  ln -T -- "$env_tmp" .env.compose.local
)
```

Keep the hash single-quoted in the dotenv file so Compose preserves the `$` characters literally.

Verify file metadata without displaying contents:

```bash
test -f .env.compose.local && test ! -L .env.compose.local &&
  test "$(stat -c '%a' .env.compose.local)" = 600 &&
  git check-ignore -q -- .env.compose.local
```

Continue only if the check exits successfully. Compose reads this file on the host, and the project bind mount also makes it visible inside containers. Use the exact filename `.env.compose.local` to avoid Symfony's `.env.local` loading rules. Restrict host and Docker access and use a trusted local builder for the project build context.

## Validate and Start the Dev Stack

This VDS runbook is protected mode only. On a developer workstation use the separate standalone `compose.local.yaml`; do not use it here. Before startup, confirm public firewall policy blocks ports 8080 and 5432. Compose binds both host listeners to loopback; production suppresses PostgreSQL publication entirely.

Clear shell overrides for the admin variables, then validate Compose without printing the resolved configuration, which contains the admin values.

```bash
unset ADMIN_USER ADMIN_PASSWORD_HASH
docker compose --env-file .env --env-file .env.compose.local config --quiet
```

Start the development stack:

```bash
docker compose --env-file .env --env-file .env.compose.local up -d --build
docker compose --env-file .env --env-file .env.compose.local ps
```

After securely updating the env file for credential rotation, repeat validation and recreate only `app` on the running stack.

```bash
docker compose --env-file .env --env-file .env.compose.local up -d --no-deps --no-build --force-recreate app
```

## Access Through a Verified SSH Tunnel

Do not use HTTP Basic Auth over public HTTP. The development Nginx configuration serves HTTP on port 80, published as port `8080` on the VDS. The current production overlay leaves that port published and provides no HTTPS. Public access requires a separately configured TLS ingress with direct HTTP access to the backend blocked.

First compare the server's ED25519 host-key fingerprint with the fingerprint obtained from the trusted VDS provider console. On that console, the operator can display it with:

```bash
ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub -E sha256
```

Once the fingerprint matches, ensure the verified host key is present in the client's `known_hosts`. Set `VDS_SSH_TARGET` to the verified `user@host`, then establish the tunnel from the client.

```bash
ssh -N \
  -o StrictHostKeyChecking=yes \
  -o ExitOnForwardFailure=yes \
  -o ForwardAgent=no \
  -L 127.0.0.1:18080:127.0.0.1:8080 \
  "${VDS_SSH_TARGET:?Set VDS_SSH_TARGET to user@host}"
```

Keep this process running. From another client terminal, verify the anonymous admin request returns `401` and a Basic challenge:

```bash
curl --noproxy '*' -sS -o /dev/null -D - http://127.0.0.1:18080/admin
```

Expect status `401` and a `WWW-Authenticate` header with the `Basic` scheme. Then open `http://127.0.0.1:18080/admin` in a browser on the same client and enter the admin credentials in its authentication prompt. Stop the tunnel with Ctrl+C when finished.

## Troubleshooting Boundaries

- A nonzero `config --quiet` result means Compose validation failed; do not recreate services until resolved.
- If the anonymous request does not return `401`, check the tunnel target, web/app health, and the effective Compose project before changing configuration.
- This procedure is for the dev stack. Production has a separate environment, secrets, and deployment process; `compose.prod.yaml` alone is not a TLS ingress.
## Focused security regression checks

Run PHP tests inside an isolated test container with test-only environment and writable test cache, not in the live app container:

```sh
php bin/phpunit tests/Unit/Admin/AdminAuthPolicyTest.php tests/Functional/Admin/AdminAuthModesTest.php
```

The tests inject marker state through `AdminAuthMarkers`; no manually installed `/run` file is required. They exercise HTTP without the startup wrapper and the real CML checkauth/session/init flow. Compose merge regression checks do not start services:

```sh
python3 -B -m unittest discover -s tests/Deployment -p 'test_*.py' -v
```

The matrix covers every non-repeating selection/order of the three supplied files, including invalid standalone production. It guards against accidental file ordering, not a Docker administrator deliberately deleting/replacing mounts or launching standalone local on a VDS.
