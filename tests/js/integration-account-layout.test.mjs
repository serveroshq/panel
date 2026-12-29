import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { resolve } from 'node:path';
import test from 'node:test';
import vue from '@vitejs/plugin-vue';
import { i18nVue } from 'laravel-vue-i18n';
import { createServer } from 'vite';
import { createSSRApp, h } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { createInertiaApp } from '@inertiajs/vue3';

// The integration account page, rendered for real on the server: the two kinds
// of provider put the account's details in different columns. OpenBao has no
// panels of its own, so its allowed paths, used-for lines and capabilities move
// into the main column; a provider with panels keeps them in the side rail.

// The page imports the routes Wayfinder writes at build time.
const generated = existsSync(resolve('resources/js/routes'));

const base = {
    workspace: { slug: 'ws', url: 'https://ws.serveros.test' },
    integration: {
        id: 1,
        provider: 'openbao',
        providerName: 'OpenBao',
        logo: 'openbao',
        label: 'bao.example.com',
        status: 'connected',
        attention: false,
        summary: 'secret on bao.example.com',
        facts: [{ label: 'Address', value: 'bao.example.com' }],
        lastCheckedAt: null,
        lastError: null,
        createdAt: null,
        createdBy: null,
    },
    provider: {
        key: 'openbao',
        name: 'OpenBao',
        fields: [],
        capabilities: [
            {
                key: 'secrets_mount',
                label: 'Check the secrets mount',
                description: 'Signs in and checks the mount can be read.',
            },
        ],
        multiple: true,
    },
    usage: ['No app reads its settings from it yet.'],
    dependents: [],
    managesServers: false,
    hasOwnPanels: false,
    canMakeServers: false,
    canImport: false,
    operations: [],
    openBaoPaths: {
        paths: ['secret/apps'],
        stale: [],
        mount: 'secret',
        kv: 2,
    },
};

/** Renders the page for $props, as Inertia does on the server, and splits the columns apart. */
async function columns(t, pageProps) {
    const vite = await createServer({
        configFile: false,
        envDir: false,
        plugins: [vue()],
        resolve: { alias: { '@': resolve('resources/js') } },
        server: { middlewareMode: true, ws: false, watch: null },
        optimizeDeps: { noDiscovery: true },
    });
    t.after(() => vite.close());
    const { default: Page } = await vite.ssrLoadModule(
        '/resources/js/pages/workspace/IntegrationShow.vue',
    );
    const render = await createInertiaApp({
        id: 'app',
        resolve: () => Page,
        setup: ({ App, props, plugin }) => {
            const app = createSSRApp({ render: () => h(App, props) });
            app.use(plugin);
            app.use(i18nVue, { lang: 'en', resolve: () => ({}) });
            return app;
        },
    });
    const page = {
        component: 'workspace/IntegrationShow',
        props: pageProps,
        url: '/ws/integrations/1',
        version: '1',
        clearHistory: false,
        encryptHistory: false,
    };
    const { body } = await render(page, renderToString);
    const aside = body.indexOf('<aside');
    assert.ok(aside > 0, 'the page has a side rail');

    return { main: body.slice(0, aside), rail: body.slice(aside) };
}

await test(
    'OpenBao’s details are in the main column, not the side rail',
    { skip: !generated },
    async (t) => {
        const { main, rail } = await columns(t, base);

        assert.match(main, /Allowed paths/);
        assert.match(main, /secret\/apps/);
        assert.match(main, /Used for/);
        assert.match(main, /What it can do/);
        assert.doesNotMatch(rail, /Allowed paths/);
        assert.doesNotMatch(rail, /Used for/);
        assert.doesNotMatch(rail, /What it can do/);
        assert.match(rail, /Account/);
        assert.match(rail, /Disconnect/);
    },
);

await test(
    'a provider with panels of its own keeps its details in the side rail',
    { skip: !generated },
    async (t) => {
        const { main, rail } = await columns(t, {
            ...base,
            integration: {
                ...base.integration,
                provider: 'hetzner',
                providerName: 'Hetzner Cloud',
                logo: 'hetzner',
            },
            provider: {
                ...base.provider,
                key: 'hetzner',
                name: 'Hetzner Cloud',
            },
            usage: ['web-1 is linked to its server here.'],
            hasOwnPanels: true,
            openBaoPaths: null,
        });

        assert.doesNotMatch(main, /Used for/);
        assert.doesNotMatch(main, /What it can do/);
        assert.match(rail, /Used for/);
        assert.match(rail, /What it can do/);
        assert.doesNotMatch(rail, /Allowed paths/);
    },
);
