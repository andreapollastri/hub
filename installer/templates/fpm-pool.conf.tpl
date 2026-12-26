; Managed by Hub: hub-admin writes this file again on every update.
[hub]
user = hub
group = hub

listen = /run/php/hub.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660

; A clone or a push keeps one worker busy for as long as it lasts. The number follows the
; memory of the server (one worker for every 128 MB, between 4 and 24).
pm = dynamic
pm.max_children = __WORKERS__
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4

; Hub gives a clone or a push an hour (the same limit is in the nginx configuration)
request_terminate_timeout = 3600s

; git is run by PHP: it needs a PATH and a home
env[PATH] = /usr/local/bin:/usr/bin:/bin
env[HOME] = __DATA_DIR__

; A first push of an old repository can be hundreds of megabytes. Hub streams the body to Git,
; so memory_limit does not grow with it.
php_admin_value[post_max_size] = 2G
php_admin_value[upload_max_filesize] = 2G
php_admin_value[max_execution_time] = 3600
php_admin_value[memory_limit] = 256M
