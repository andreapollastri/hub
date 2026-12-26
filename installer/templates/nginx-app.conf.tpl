# Managed by Hub: hub-admin writes this file again on every update.
# Your own directives go in /etc/nginx/snippets/hub-local.conf: it is included at the end of
# this file and never touched.

root __APP_DIR__/public;
charset utf-8;
server_tokens off;

# A push is one request whose body is the pack of the new objects, and Git sends a big pack
# "chunked", with no length. nginx keeps the first megabyte in memory and the rest in a
# temporary file (/var/lib/nginx/body), then hands PHP a request of a known length, which
# PHP-FPM needs.
client_max_body_size 2g;
client_body_buffer_size 1m;

gzip_types text/css application/javascript application/json image/svg+xml;
gzip_vary on;

# Let's Encrypt checks the domain here, for the first certificate and at every renewal
location ^~ /.well-known/acme-challenge/ {
    allow all;
    root __ACME_ROOT__;
    default_type text/plain;
    try_files $uri =404;
}

# The built interface: a file name changes when its content does
location ^~ /build/assets/ {
    expires 1y;
    add_header Cache-Control "public, immutable";
    try_files $uri =404;
}

# The dot files of public/ itself. Only at the top: see below.
location ~ ^/\.(?!well-known/) {
    return 404;
}

location / {
    try_files $uri /index.php?$query_string;
}

# Only the front controller is PHP. A repository is full of addresses that end in .php
# (.../blob/main/app/Models/User.php) and of names that start with a dot (.env.example,
# .github/): they are pages of Hub, not files of this server, so no rule here may catch them.
location = /index.php {
    include fastcgi.conf;
    fastcgi_pass unix:/run/php/hub.sock;
    # Hub gives a clone or a push an hour (the same limit is in the PHP-FPM pool)
    fastcgi_read_timeout 3600s;
    fastcgi_send_timeout 3600s;
}

include /etc/nginx/snippets/hub-local[.]conf;
