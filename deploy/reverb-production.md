# Reverb in production

Reverb listens on 127.0.0.1:8080 and the web server proxies `/app` (WebSocket) and `/apps` (publish API) to it,
so browsers connect to `wss://zelorainfotech.com/app/<key>` on port 443.

## 1. Server `.env`

```
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=695969
REVERB_APP_KEY=ff8d32779fb5f92545c6
REVERB_APP_SECRET=<generate: openssl rand -hex 16>
# The API publishes to Reverb on the same machine (no trip through Cloudflare). Browsers use the public wss:// address instead.
REVERB_HOST=127.0.0.1
REVERB_PORT=8080
REVERB_SCHEME=http
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=8080
REVERB_ALLOWED_ORIGINS=zelorainfotech.com
```

The key must match `realtime.key` in the Angular `environment.production.ts`. Then `php artisan config:cache`.

The API lives at `https://zelorainfotech.com/sharp/backend`; Reverb sits beside it on the same domain, outside `/sharp`.

## 2. Keep it running (Supervisor, `/etc/supervisor/conf.d/sharp-reverb.conf`)

```
[program:sharp-reverb]
command=php /path/to/sharp-api/artisan reverb:start --host=127.0.0.1 --port=8080
directory=/path/to/sharp-api
autostart=true
autorestart=true
user=www-data
numprocs=1
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile=/var/log/sharp-reverb.log
minfds=10000
```

`supervisorctl reread && supervisorctl update`. Restart it after every deploy: `supervisorctl restart sharp-reverb`.
Raise the open-file limit (`ulimit -n`) for more than ~1000 connections.

## 3a. Nginx (inside the `server { listen 443 ssl; ... }` block)

```
location /app  { proxy_http_version 1.1; proxy_set_header Upgrade $http_upgrade; proxy_set_header Connection "Upgrade";
                 proxy_set_header Host $host; proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
                 proxy_set_header X-Forwarded-Proto $scheme; proxy_read_timeout 120s; proxy_pass http://127.0.0.1:8080; }
location /apps { proxy_http_version 1.1; proxy_set_header Host $host; proxy_set_header X-Forwarded-Proto $scheme;
                 proxy_pass http://127.0.0.1:8080; }
```

## 3b. Apache (`a2enmod proxy proxy_http proxy_wstunnel rewrite`)

```
RewriteEngine On
RewriteCond %{HTTP:Upgrade} =websocket [NC]
RewriteRule ^/app/(.*)$ ws://127.0.0.1:8080/app/$1 [P,L]
ProxyPass        /app  http://127.0.0.1:8080/app
ProxyPassReverse /app  http://127.0.0.1:8080/app
ProxyPass        /apps http://127.0.0.1:8080/apps
ProxyPassReverse /apps http://127.0.0.1:8080/apps
```

## 3c. Cloudflare

WebSockets are on by default and pass on 443 (SSL mode Full or Full strict). Do not add a cache rule for `/app*` or `/apps*`.
If the server uses a firewall, port 8080 stays closed to the outside: only the local proxy needs it.

## 4. Check

- `curl -i https://zelorainfotech.com/apps/695969/events` returns 4xx JSON (not 404 HTML): the proxy reaches Reverb.
- Browser DevTools, Network, WS: `wss://zelorainfotech.com/app/<key>` stays open (101).
- Private channels also need `POST /sharp/backend/broadcasting/auth` to answer 200 with the sign-in cookie.
