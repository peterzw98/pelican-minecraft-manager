#!/bin/sh
# Run from the repository root with rootless Podman.
set -eu
podman run --rm --network none --entrypoint sh \
    -v "$PWD:/mm:ro" -e APP_ENV=local -e APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
    -e CACHE_STORE=array -e DB_CONNECTION=sqlite -e DB_DATABASE=/tmp/test.sqlite \
    ghcr.io/pelican/panel:v1.0.1 -ec '
        touch /tmp/test.sqlite
        php artisan migrate --force >/dev/null
        mkdir plugins/minecraft-manager
        cp -r /mm/database /mm/src /mm/resources /mm/config /mm/plugin.json plugins/minecraft-manager/
        php artisan p:plugin:install minecraft-manager
        php artisan p:plugin:list
        php artisan route:list --path=minecraft-manager
        php /mm/tests/panel.php
    '
