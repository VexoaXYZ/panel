<?php

return [
    'name' => 'OpenBao',
    'category' => 'Infrastructure',
    'description' => 'Open source fork of Vault for secrets and keys, stored on disk.',
    'icon' => 'openbao',
    'kind' => 'compose',
    'port' => 8200,
    'web' => true,
    'port_editable' => true,
    'health' => '/v1/sys/health?uninitcode=200&sealedcode=200',
    'notes' => 'Open /ui to initialise it and save the unseal keys and root token somewhere safe: they are shown once, and ServerOS never sees them. It starts sealed after every restart, so unseal it again from the UI. To connect it under Integrations, give it a domain, then make a key-value mount, a read-only policy and an AppRole: docs/openbao.md in the panel repository has the commands.',
    'env' => [],
    'files' => [
        'compose.yaml' => <<<'YAML'
services:
  openbao:
    image: openbao/openbao:2.7
    restart: unless-stopped
    command: ["server", "-config=/etc/openbao/openbao.hcl"]
    cap_add: [IPC_LOCK]
    # Published on the machine's 127.0.0.1 only: the proxy's https address at
    # the app's domain is the one meant for other computers.
    ports:
      - "127.0.0.1:${PORT}:8200"
    volumes:
      - ./openbao.hcl:/etc/openbao/openbao.hcl:ro
      - data:/openbao/file
volumes:
  data:
YAML,
        'openbao.hcl' => <<<'HCL'
# Integrated storage (raft) with one node. The data volume is mounted at
# /openbao/file, the folder the image lets OpenBao write to.
storage "raft" {
  path    = "/openbao/file/raft"
  node_id = "openbao"
}

# No TLS here: the machine's proxy has the certificate. OpenBao listens on
# every interface in its container, since Docker forwards the published port
# to the container's own address, so on the machine itself it answers plain
# http. ServerOS connects it only over https.
listener "tcp" {
  address     = "0.0.0.0:8200"
  tls_disable = true
}

ui            = true
disable_mlock = true
api_addr      = "http://127.0.0.1:8200"
cluster_addr  = "http://127.0.0.1:8201"
HCL,
    ],
];
