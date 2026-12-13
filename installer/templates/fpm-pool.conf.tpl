; Managed by the Hub installer.
[hub]
user = hub
group = hub

listen = /run/php/hub.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

pm = dynamic
pm.max_children = 12
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4

request_terminate_timeout = 600s

; git is run by PHP: it needs a PATH and a home
env[PATH] = /usr/local/bin:/usr/bin:/bin
env[HOME] = __DATA_DIR__

; A first push of an old repository can be hundreds of megabytes. Hub streams the body to Git,
; so memory_limit does not grow with it.
php_admin_value[post_max_size] = 2G
php_admin_value[upload_max_filesize] = 2G
php_admin_value[max_execution_time] = 600
php_admin_value[memory_limit] = 256M
