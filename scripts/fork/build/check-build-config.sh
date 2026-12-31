#!/bin/sh
# Sourced before Composer, npm, or application callbacks in either phase.
for entry in config config.php .env .env.* user_code/config.php user_code/.env user_code/.env.* \
	user_code/early_bootstrap.php user_code/bootstrap.php; do
	case "$entry" in .env.dist|.env.docker.dist|.env.test.example) continue ;; esac
	if [ -e "$entry" ] || [ -L "$entry" ]; then
		echo "Unexpected configuration or bootstrap path: $entry" >&2
		exit 1
	fi
done
