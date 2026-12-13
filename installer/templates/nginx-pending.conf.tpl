# Managed by Hub: hub-admin writes this file again on every update.
# Hub is meant to answer over HTTPS and has no certificate yet. Until  hub-admin certificate
# succeeds it answers this server only (its own checks) and Let's Encrypt: a password or a
# token must not travel over plain HTTP.
server {
    listen 80;
    __V6__listen [::]:80;
    server_name __DOMAIN__;

    allow 127.0.0.1;
    allow ::1;
    deny all;
    error_page 403 = @waiting;

    location @waiting {
        default_type text/plain;
        return 503 "Hub is installed here, but it has no certificate yet and does not answer without one.\nOn the server: sudo hub-admin certificate\n";
    }

    include /etc/nginx/snippets/hub-app.conf;
}
