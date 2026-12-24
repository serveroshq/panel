<?php

return [
    'name' => 'sproutd',
    'category' => 'Infrastructure',
    'description' => 'Run Cloudflare Workers-style apps on your own Linux server, compiled ahead of time to native code. Maintained by the Sproutboat team.',
    'icon' => 'server',
    'kind' => 'compose',
    'port' => 8787,
    'web' => true,
    'port_editable' => true,
    'health' => '/ready',
    'notes' => 'Put compiled apps in the apps volume (/apps) under NAME/module.so, NAME/wrangler.jsonc and NAME/build.json, or mount a folder of projects there with the full image. State lives in /data and compiled builds, the kit cache and Zig live in /cache. sproutd routes by Host header, so add each app\'s hostname to routes in its wrangler.jsonc; requests for a host no app claims answer 404, and /ready answers 200 while serving. Apps run as the container user in open mode: deploy apps you trust.',
    'env' => [],
    'files' => [
        'compose.yaml' => <<<'YAML'
services:
  sproutd:
    image: ghcr.io/sproutboat/sproutd:2026.12.18
    restart: unless-stopped
    ports:
      - "127.0.0.1:${PORT}:8787"
    volumes:
      - apps:/apps
      - data:/data
      - cache:/cache
volumes:
  apps:
  data:
  cache:
YAML,
    ],
];
