<?php

$runtime = __DIR__.'/openreply';

return [
    'name' => 'OpenReply',
    'category' => 'Self-hosted',
    'description' => 'Instagram comment-to-DM automation: a keyword in a comment sends your link by DM.',
    'icon' => 'chat',
    'kind' => 'compose',
    'port' => 3000,
    'web' => true,
    'port_editable' => true,
    'health' => '/api/health',
    'health_retries' => 30,
    'setup_warnings' => [
        'No published image is available. Installation builds pinned upstream source, so the first deploy takes several minutes and needs about 2 GB of memory.',
        'Add a public HTTPS domain. Instagram and Zernio send their webhooks to it, and sign-in links point to it.',
    ],
    'notes' => 'Sign in with an email magic link, then connect Instagram in Settings: with a Meta app (fill in the Instagram fields) or with Zernio (an API key in Settings, no Meta app). Point the Meta webhook at /api/webhook with the generated verify token. Set Allowed emails, or anyone who reaches the domain can make an account.',
    'env' => [
        ['key' => 'NEXTAUTH_URL', 'label' => 'Public URL', 'default' => '{url}'],
        ['key' => 'EMAIL_FROM', 'label' => 'Email from', 'default' => '', 'required' => true, 'hint' => 'Like OpenReply <login@example.com>. Sign-in links come from this address.'],
        ['key' => 'RESEND_API_KEY', 'label' => 'Resend API key', 'default' => '', 'secret' => true, 'hint' => 'Sends the sign-in emails. Leave empty if you fill in SMTP server.'],
        ['key' => 'EMAIL_SERVER', 'label' => 'SMTP server', 'default' => '', 'secret' => true, 'hint' => 'Optional, in place of Resend. Like smtps://user:password@mail.example.com:465, with @ in the user or password written as %40.'],
        ['key' => 'ALLOWED_EMAILS', 'label' => 'Allowed emails', 'default' => '', 'hint' => 'Comma separated. Only these addresses can sign in. Empty lets anyone sign up.'],
        ['key' => 'INSTAGRAM_APP_ID', 'label' => 'Instagram app ID', 'default' => '', 'hint' => 'For a Meta app. Not needed with Zernio.'],
        ['key' => 'INSTAGRAM_APP_SECRET', 'label' => 'Instagram app secret', 'default' => '', 'secret' => true, 'hint' => 'For a Meta app. Not needed with Zernio.'],
        ['key' => 'FACEBOOK_APP_SECRET', 'label' => 'Facebook app secret', 'default' => '', 'secret' => true, 'hint' => 'For a Meta app: it checks webhook signatures. Not needed with Zernio.'],
        ['key' => 'WEBHOOK_VERIFY_TOKEN', 'label' => 'Webhook verify token', 'default' => '{random:32}', 'secret' => true, 'hint' => 'Paste it into the Meta webhook settings.'],
        ['key' => 'NEXTAUTH_SECRET', 'label' => 'Auth secret', 'default' => '{random:48}', 'secret' => true],
        ['key' => 'CRON_SECRET', 'label' => 'Cron secret', 'default' => '{random:48}', 'secret' => true],
        ['key' => 'ENCRYPTION_SECRET', 'label' => 'Encryption secret', 'default' => '{random:64}', 'secret' => true, 'hint' => 'Encrypts Instagram tokens. Changing it disconnects every account.'],
        ['key' => 'DB_PASSWORD', 'label' => 'Database password', 'default' => '{random:24}', 'secret' => true],
    ],
    'files' => [
        'Dockerfile' => file_get_contents($runtime.'/Dockerfile'),
        'env.sh' => file_get_contents($runtime.'/env.sh'),
        'compose.yaml' => <<<'YAML'
x-openreply: &openreply
  build: .
  restart: unless-stopped
  depends_on:
    db:
      condition: service_healthy
    redis:
      condition: service_healthy
  environment:
    NEXTAUTH_URL: ${NEXTAUTH_URL}
    NEXTAUTH_SECRET: ${NEXTAUTH_SECRET}
    CRON_SECRET: ${CRON_SECRET}
    ENCRYPTION_SECRET: ${ENCRYPTION_SECRET}
    DB_PASSWORD: ${DB_PASSWORD}
    REDIS_URL: redis://redis:6379
    EMAIL_FROM: ${EMAIL_FROM}
    RESEND_API_KEY: ${RESEND_API_KEY}
    EMAIL_SERVER: ${EMAIL_SERVER}
    ALLOWED_EMAILS: ${ALLOWED_EMAILS}
    INSTAGRAM_APP_ID: ${INSTAGRAM_APP_ID}
    INSTAGRAM_APP_SECRET: ${INSTAGRAM_APP_SECRET}
    FACEBOOK_APP_SECRET: ${FACEBOOK_APP_SECRET}
    WEBHOOK_VERIFY_TOKEN: ${WEBHOOK_VERIFY_TOKEN}
    CRON_BASE_URL: http://web:3000

services:
  web:
    <<: *openreply
    command: ["sh", "-c", "npx prisma migrate deploy && exec npm run start"]
    ports:
      - "127.0.0.1:${PORT}:3000"
  worker:
    <<: *openreply
    command: ["npm", "run", "worker"]
  cron:
    <<: *openreply
    depends_on: [web]
    command: ["sh", "scripts/cron.sh"]
  db:
    image: postgres:16
    restart: unless-stopped
    environment:
      POSTGRES_DB: openreply
      POSTGRES_USER: openreply
      POSTGRES_PASSWORD: ${DB_PASSWORD}
    healthcheck:
      test: ["CMD-SHELL", "pg_isready -U openreply -d openreply"]
      interval: 5s
      timeout: 5s
      retries: 20
    volumes:
      - db:/var/lib/postgresql/data
  redis:
    image: redis:7-alpine
    restart: unless-stopped
    command: ["redis-server", "--appendonly", "yes"]
    healthcheck:
      test: ["CMD", "redis-cli", "ping"]
      interval: 5s
      timeout: 5s
      retries: 20
    volumes:
      - redis:/data

volumes:
  db:
  redis:
YAML,
    ],
];
