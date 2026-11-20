# Dev Admin Access on a VDS

This runbook configures the Symfony HTTP Basic Auth account for the development Compose stack. Run commands from the repository root on the VDS. It does not apply to production deployment.

## Requirements

- Docker Compose v2, Bash, and a local PHP CLI compatible with the project's installed Composer dependencies (`vendor/autoload.php`). This lets you generate the hash before starting the stack.
- A trusted SSH host key fingerprint, verified using the VDS provider's trusted console before connecting.
- An admin password entered through a trusted terminal that does not record input.

The `app` service requires `ADMIN_USER` and `ADMIN_PASSWORD_HASH` through Compose interpolation. Symfony uses the `auto` password hasher. Keep the plaintext password out of command arguments, shell history, logs, chat, and source control.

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

Before startup, ensure TCP port `8080` is unreachable from public networks while remaining reachable on `127.0.0.1` on the VDS. The default Compose port mapping binds on all interfaces. Use a provider firewall or a loopback-only binding in your deployment and verify the restriction before entering any credentials.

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