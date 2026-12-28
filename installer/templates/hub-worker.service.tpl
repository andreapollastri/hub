# Managed by Hub: hub-admin writes this file again on every update.
#
# The worker: what nobody should wait for (webhooks, mail), and what runs by the clock (the scheduled
# pipelines). It has the rights of the web application, and no more.
[Unit]
Description=Hub worker
After=network-online.target
Wants=network-online.target

[Service]
User=hub
Group=hub
WorkingDirectory=__APP_DIR__
Environment=HOME=__DATA_DIR__ LANG=C.UTF-8 PATH=/usr/local/bin:/usr/bin:/bin
ExecStart=/usr/bin/php __APP_DIR__/artisan hub:worker
Restart=always
RestartSec=5
TimeoutStopSec=60

NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=full

[Install]
WantedBy=multi-user.target
