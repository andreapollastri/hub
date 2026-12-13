# Managed by the Hub installer. Edit it, then run: systemctl reload caddy

__SITE_ADDRESS__ {
	root * __APP_DIR__/public
	encode zstd gzip

	# A push is one request whose body is the pack of the new objects
	request_body {
		max_size 2GB
	}

	php_fastcgi unix//run/php/hub.sock {
		read_timeout 600s
		write_timeout 600s
	}

	file_server
}
