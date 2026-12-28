# Managed by Hub: hub-admin writes this file again on every update.
#
# The runner of the pipelines: it takes the runs from the "pipelines" queue, one at a time, and
# runs each job in a Docker container. It is the only part of Hub that may talk to Docker: the
# group is given to this service alone, and not to the web application.
[Unit]
Description=Hub pipelines runner
After=network-online.target docker.service
Wants=network-online.target
Requires=docker.service

[Service]
User=hub
Group=hub
SupplementaryGroups=docker
WorkingDirectory=__APP_DIR__
Environment=HOME=__DATA_DIR__ LANG=C.UTF-8 PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin DOCKER_CONFIG=__CACHE_DIR__/docker

# A runner that starts has nothing running: what the last one left half-way is marked as failed.
ExecStartPre=/usr/bin/php __APP_DIR__/artisan hub:pipelines-reap --all
# It leaves by itself every hour, between two runs, and comes back with fresh memory.
ExecStart=/usr/bin/php __APP_DIR__/artisan queue:work --queue=pipelines --tries=1 --timeout=0 --sleep=2 --max-time=3600
Restart=always
RestartSec=3
TimeoutStopSec=30

NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full

[Install]
WantedBy=multi-user.target
