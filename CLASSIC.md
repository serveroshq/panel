# The classic dashboard

This branch is the dashboard as it was before 29 December 2026, for people who
chose Classic in Settings › Appearance. It isn't developed: it only changes if a
fix can't wait. It goes on 31 March 2027.

`npx vp build` writes `public/build-classic`, which the panel serves beside its
own build (`App\Support\ClassicDashboard` on main). Write the route helpers first
with the address the panel is served from:

```sh
APP_URL=https://serveros.com APP_DOMAIN=serveros.com php artisan wayfinder:generate --with-form
```

The self-hosted image takes a finished build from the `classic-dashboard-build`
branch, at the commit pinned in `docker/self-hosted/Dockerfile`. serveros.com
keeps its own copy, which also has the hosted pages.
