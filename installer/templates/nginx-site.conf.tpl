# Managed by the Hub installer. Edit it, then run: nginx -t && systemctl reload nginx
server {
    listen 80;
    listen [::]:80;
    server_name __DOMAIN__;

    root __APP_DIR__/public;
    index index.php;
    charset utf-8;

    # A push is one request whose body is the pack of the new objects, and Git sends a big
    # pack "chunked", with no length. nginx keeps the first megabyte in memory and the rest in a
    # temporary file (/var/lib/nginx/body), then hands PHP a request of a known length, which
    # PHP-FPM needs. It is also why Hub does not sit behind a web server that cannot do this.
    client_max_body_size 2g;
    client_body_buffer_size 1m;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/hub.sock;
        fastcgi_read_timeout 600s;
        fastcgi_send_timeout 600s;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }
}
