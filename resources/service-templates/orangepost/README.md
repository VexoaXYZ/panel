OrangePost local runtime
=======================

The marketplace offers the upstream Deploy to Cloudflare flow and a local Docker
installation. The latter bundles upstream commit
`60ce0d9d5a2f8b56d92c9594efed2cffd8364480` with a Node 24 adapter. Keep this pin in
sync with the compatibility tests when upgrading upstream.

Local installs use SQLite in `/data/orangepost.sqlite`, with upstream migrations
applied transactionally once. Back up the Docker `data` volume. Admin tokens and
SMTP credentials come from the panel's deployment settings. Sending uses SMTP
with certificate verification and mandatory TLS by default. Port 587 uses
STARTTLS; set implicit TLS to true for port 465. Disabling mandatory TLS is only
needed for a trusted local relay or test server.

Webhook jobs and retries persist in the same SQLite database. One process drains
them and runs upstream scheduled work once a minute. Event fan-out queues batches
atomically. Failed webhook jobs are
retained after nine attempts. Run a single replica per data volume.

SMTP acceptance records a sent message, not inbox delivery. Cloudflare inbound
email and delivery, bounce and complaint events are unavailable locally. Automatic
safety rules that rely on those events cannot observe SMTP delivery feedback.
Upstream blocks gradual broadcasts and broadcasts to more than 100 recipients
without delivery feedback. Select all-at-once delivery for smaller local
broadcasts; ongoing sends also pause if feedback stays absent for 30 minutes.
Manage sender verification, DKIM, SPF and DMARC with the SMTP provider. The
Cloudflare option retains upstream Cloudflare functionality. Use a public HTTPS
domain for tracking links, unsubscribe pages and editor images.

To verify an upstream upgrade, install its dependencies in a throwaway checkout,
then run from this directory:

```sh
npm ci
npx esbuild /path/to/orangepost/src/worker/index.ts --bundle --platform=node --format=esm --outfile=/path/to/orangepost/worker.mjs
ORANGEPOST_SOURCE=/path/to/orangepost node --test runtime.test.mjs
```

The tests apply all migrations, check transactional rollback and persistence,
restart the webhook queue during a retry, and exercise the upstream API through a
local SMTP server, including authentication, idempotency and scheduled sending.
They also exercise upstream webhook fan-out, signatures and retries across a
restart. CI runs these checks against the same revision pinned in the Dockerfile.
