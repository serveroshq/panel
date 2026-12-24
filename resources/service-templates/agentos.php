<?php

return [
    'name' => 'AgentOS',
    'category' => 'Self-hosted',
    'description' => 'Run a team of OpenClaw agents. Assign tasks, review their work and approve actions from one dashboard.',
    'icon' => 'bot',
    'kind' => 'compose',
    'port' => 3000,
    'web' => true,
    'port_editable' => true,
    'health' => '/api/health',
    'notes' => 'Requires Linux x86-64 and an HTTPS domain. Sign in as admin with the generated password, then connect a model in Setup Center. The password only initializes a new installation. Keep the Gateway and API tokens private. Back up both volumes together.',
    'env' => [
        ['key' => 'AGENTOS_TRUSTED_OPERATOR_ORIGINS', 'label' => 'Public HTTPS URL', 'default' => '{url}'],
        ['key' => 'AGENTOS_INITIAL_ADMIN_PASSWORD', 'label' => 'Initial admin password', 'default' => '{random:32}', 'secret' => true],
        ['key' => 'AGENTOS_API_TOKEN', 'label' => 'AgentOS API token', 'default' => '{random:32}', 'secret' => true],
        ['key' => 'OPENCLAW_GATEWAY_TOKEN', 'label' => 'OpenClaw Gateway token', 'default' => '{random:32}', 'secret' => true],
    ],
    'files' => [
        'compose.yaml' => <<<'YAML'
services:
  gateway:
    image: ghcr.io/openclaw/openclaw:2026.11.10@sha256:230afbdd8344310cac1e2d8e5dfad67315e82f3757692014310e77653639acb0
    platform: linux/amd64
    restart: unless-stopped
    command: ["node", "openclaw.mjs", "gateway", "run", "--bind", "loopback", "--auth", "token", "--allow-unconfigured"]
    environment:
      OPENCLAW_GATEWAY_TOKEN: ${OPENCLAW_GATEWAY_TOKEN}
    healthcheck:
      test: ["CMD", "curl", "-fsS", "http://127.0.0.1:18789/readyz"]
      interval: 30s
      timeout: 5s
      start_period: 120s
    # Both services use the same loopback interface. Only AgentOS is published.
    ports:
      - "127.0.0.1:${PORT}:3000"
    volumes:
      - home:/home/node
  agentos:
    image: ghcr.io/openclaw/openclaw:2026.11.10@sha256:230afbdd8344310cac1e2d8e5dfad67315e82f3757692014310e77653639acb0
    platform: linux/amd64
    restart: unless-stopped
    network_mode: service:gateway
    depends_on:
      gateway:
        condition: service_healthy
        restart: true
    environment:
      OPENCLAW_GATEWAY_TOKEN: ${OPENCLAW_GATEWAY_TOKEN}
      OPENCLAW_GATEWAY_URL: ws://127.0.0.1:18789
      AGENTOS_TRUSTED_OPERATOR_ORIGINS: ${AGENTOS_TRUSTED_OPERATOR_ORIGINS}
      AGENTOS_INITIAL_ADMIN_PASSWORD: ${AGENTOS_INITIAL_ADMIN_PASSWORD}
      AGENTOS_API_TOKEN: ${AGENTOS_API_TOKEN}
      AGENTOS_PACKAGE_RUNTIME: "1"
      AGENTOS_RUNTIME_DIR: /home/node/.config/agentos
      HOSTNAME: 0.0.0.0
      PORT: "3000"
    volumes:
      - home:/home/node
      - agentos:/home/node/.config
    entrypoint: ["tini", "-s", "--", "sh", "-ec"]
    command:
      - |
        umask 077
        test -n "$$AGENTOS_INITIAL_ADMIN_PASSWORD"
        test -n "$$AGENTOS_API_TOKEN"
        cd /home/node/.config
        if [ ! -f agentos-0.11.1.tgz ]; then
          curl -fsSL --retry 3 -o download.tmp https://github.com/SapienXai/AgentOS/releases/download/agentos-v0.11.1/agentos-linux-x64.tgz
          mv download.tmp agentos-0.11.1.tgz
        fi
        echo '551622cb55ca7c3b85f96518a2f686f5b9530506fba48917734c828d1c9f9bec  agentos-0.11.1.tgz' | sha256sum -c - || { rm -f agentos-0.11.1.tgz; exit 1; }
        tar -xzf agentos-0.11.1.tgz -C /tmp
        exec node /tmp/package/bundle/server.js
    healthcheck:
      test: ["CMD", "curl", "-fsS", "http://127.0.0.1:3000/api/health"]
      interval: 15s
      timeout: 5s
      start_period: 90s
volumes:
  home:
  agentos:
YAML,
    ],
];
