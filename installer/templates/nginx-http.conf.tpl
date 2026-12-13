# Managed by Hub: hub-admin writes this file again on every update.
# This Hub was installed for plain HTTP (HUB_HTTP_ONLY=1). The rules are in snippets/hub-app.conf.
server {
    listen 80;
    __V6__listen [::]:80;
    server_name __DOMAIN__;

    include /etc/nginx/snippets/hub-app.conf;
}
