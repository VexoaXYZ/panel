# OpenBao: from the catalog to a connected account

OpenBao is in the app catalog (Infrastructure). Deploying it gives you one node with its data on disk, behind the machine's proxy. This page is the rest: getting from that fresh install to an account under Integrations that ServerOS can sign in to. It is step 1 of [#158](https://github.com/serveroshq/panel/issues/158) written down; [integrations.md](integrations.md#secrets-openbao) has how the account works.

Give the app a domain when you deploy it. The proxy then serves it over HTTPS with its own certificate, which is the address you connect. Inside the machine OpenBao listens without TLS on `127.0.0.1` only.

## 1. Initialise and unseal

Open `https://<your domain>/ui`. OpenBao asks how many key shares to make and how many unseal it, then shows the unseal keys and the root token once. Save them somewhere safe. ServerOS never sees or stores them, so nobody can recover them for you.

OpenBao starts sealed after every restart of the app or the machine. Unseal it again from `/ui` with the keys. While it is sealed nothing can sign in to it, and Check again on its account under Integrations says "That OpenBao is sealed".

## 2. A mount, a policy and an AppRole

Run these once with the `bao` command, signed in with the root token (`bao login` asks for it): on any computer with `bao` installed and `BAO_ADDR` set to the address above, or inside the app's container after `export BAO_ADDR=http://127.0.0.1:8200`. Inside the container OpenBao has no TLS, and without `BAO_ADDR` the command tries `https://127.0.0.1:8200` and fails.

```sh
# A key-value mount for your secrets, version 2 (it keeps versions).
bao secrets enable -path=secret -version=2 kv

# A policy that only reads that mount.
bao policy write serveros - <<'EOF'
path "secret/data/*"     { capabilities = ["read"] }
path "secret/metadata/*" { capabilities = ["read"] }
EOF

# An AppRole with that policy. Its tokens are short-lived.
# The secret ID has no use limit, since every check signs in with it.
bao auth enable approle
bao write auth/approle/role/serveros \
    token_policies=serveros token_ttl=10m token_max_ttl=30m \
    secret_id_num_uses=0

# The two values to connect with.
bao read -field=role_id auth/approle/role/serveros/role-id
bao write -f -field=secret_id auth/approle/role/serveros/secret-id
```

Don't connect the root token. ServerOS refuses a sign-in with the `root` policy.

## 3. Connect it

Under Integrations, choose OpenBao and fill in:

- **OpenBao address**: `https://<your domain>`
- **AppRole role ID** and **secret ID**: the two values from step 2
- **Secrets mount**: `secret`

ServerOS signs in, checks it can see the mount, and gives the sign-in's token back. From then on the account's page shows the version, the policies and whether it still connects.

## Good to know

- The catalog app keeps its data in a Docker volume. Back the app up like any other, and keep the unseal keys apart from the backup.
- One node suits a small setup. For several nodes or automatic unsealing, run OpenBao yourself and connect that one: an account doesn't care where its OpenBao runs.
