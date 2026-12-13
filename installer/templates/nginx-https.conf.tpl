# Managed by Hub: hub-admin writes this file again on every update.
# The rules are in snippets/hub-app.conf.
server {
    listen 80;
    __V6__listen [::]:80;
    server_name __DOMAIN__;

    # Let's Encrypt comes over HTTP; everything else goes to HTTPS
    location ^~ /.well-known/acme-challenge/ {
        root __ACME_ROOT__;
        default_type text/plain;
        try_files $uri =404;
    }

    location / {
        return 301 https://$host$request_uri;
    }
}

server {
    listen 443 ssl;
    __V6__listen [::]:443 ssl;
    server_name __DOMAIN__;

    ssl_certificate     /etc/letsencrypt/live/__DOMAIN__/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/__DOMAIN__/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_session_cache shared:hub:10m;
    ssl_session_timeout 1d;

    include /etc/nginx/snippets/hub-app.conf;
}
