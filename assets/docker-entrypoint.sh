#!/usr/bin/bash

# 0 (default): configuration in config/config.php. Anything else: configuration from the environment.
export PANOPTICON_USING_ENV="${PANOPTICON_USING_ENV:-0}"

# The program files must be the ones of this image. A volume or bind mount on the program directory (e.g. left over
# from images which declared one) would silently keep other code running after an upgrade. Check before doing anything.
if [ -d /app/public ]
then
  PROGRAM_ROOT=/app/public
else
  PROGRAM_ROOT=/var/www/html
fi
if [ ! -s /usr/local/share/panopticon-build-id ] \
  || ! cmp -s /usr/local/share/panopticon-build-id "$PROGRAM_ROOT/.panopticon-build-id"
then
  echo "ERROR: The program files in $PROGRAM_ROOT do not belong to this image; refusing to start." >&2
  echo "ERROR: A volume or bind mount on $PROGRAM_ROOT keeps other program files. Save what you need from it (log/," >&2
  echo "ERROR: cache/db_backups/, user_code/, config/), remove that mount and recreate the container." >&2
  echo "ERROR: See 'Docker Build.md', Upgrading the containers." >&2
  exit 1
fi

echo "Stashing Docker environment variables"
# CRON jobs start with an empty environment. They source this file, which contains shell-quoted values and is only
# readable by the user the jobs run as. /etc/environment is not used: PAM (su, cron) reads it again and cannot
# represent every value, so it would replace correct variables with mangled ones.
CRON_ENV=/etc/panopticon-cron.env
ENV_NAMES="PANOPTICON_[A-Za-z0-9_]*|TZ|FRANKENPHP_[A-Za-z0-9_]*|CADDY_[A-Za-z0-9_]*|SERVER_NAME"
if [ "$PANOPTICON_USING_ENV" != "0" ]
then
  ENV_NAMES="$ENV_NAMES|MYSQL_DATABASE|MYSQL_USER|MYSQL_PASSWORD"
fi
# Remove what earlier versions of this script wrote into an existing container
sed -i -E '/^(ADMIN_|MYSQL_|PANOPTICON_|FRANKENPHP_|CADDY_|SERVER_NAME=|TZ=)/d' /etc/environment
( umask 077 && : > "$CRON_ENV" )
QUOTE="'\\''"
for name in $(compgen -e)
do
  if [[ $name =~ ^($ENV_NAMES)$ ]]
  then
    printf "export %s='%s'\n" "$name" "${!name//\'/"$QUOTE"}" >> "$CRON_ENV"
  fi
done
chown panopticon "$CRON_ENV"
chmod 600 "$CRON_ENV"

echo "Initialising the Custosio container runtime environment."

# Check whether I am running under FrankenPHP
if [ -d /app/public ]
then
  echo "This is the FrankenPHP container variant"
  # FrankenPHP
  export PANOPTICON_ROOT_FOLDER=/app/public

  # Make sure our user can write to Caddy files
  chown panopticon:panopticon -R /data/caddy
  chown panopticon:panopticon -R /config/caddy
else
  echo "This is the Apache container variant"
  # Apache
  export PANOPTICON_ROOT_FOLDER=/var/www/html
fi

# All files and folders must be owned by panopticon (our custom user Apache runs under)
chown -R panopticon *

# Create the configuration if there is none. An existing one is never overwritten.
if [ "$PANOPTICON_USING_ENV" = "0" ]
then
  if [ ! -f "$PANOPTICON_ROOT_FOLDER/config/config.php" ]
  then
    echo "  __"
    echo " /         /"
    echo "(___  ___ (___       ___"
    echo "    )|___)|    |   )|   )"
    echo " __/ |__  |__  |__/ |__/"
    echo "                    |"
  fi
  if ! su panopticon -c 'php "$PANOPTICON_ROOT_FOLDER/cli/panopticon.php" config:create --if-not-configured --driver mysqli --host "$PANOPTICON_DB_HOST" --user "$MYSQL_USER" --password "$MYSQL_PASSWORD" --name "$MYSQL_DATABASE" --prefix "$PANOPTICON_DB_PREFIX"'
  then
    echo "ERROR: Could not create or read the configuration; refusing to start. See the messages above." >&2
    exit 1
  fi
fi

echo "Create or update database structure..."
if ! su panopticon -c "/usr/local/bin/php $PANOPTICON_ROOT_FOLDER/cli/panopticon.php database:update"
then
  echo "ERROR: Database migration failed, refusing to start. Check the database connection and schema." >&2
  exit 1
fi
echo "Create an admin user (if necessary)..."
# Single quotes: the variables are expanded by the inner shell, so their values are never parsed as shell code.
if ! su panopticon -c 'php "$PANOPTICON_ROOT_FOLDER/cli/panopticon.php" user:create --no-interaction --if-no-superuser --username="$ADMIN_USERNAME" --password="$ADMIN_PASSWORD" --name="${ADMIN_NAME:-$ADMIN_USERNAME}" --email="$ADMIN_EMAIL"'
then
  echo "ERROR: Could not ensure that an administrator account exists; refusing to start." >&2
  echo "ERROR: For a new installation set ADMIN_USERNAME, ADMIN_EMAIL and a strong ADMIN_PASSWORD (12+ characters)." >&2
  echo "ERROR: Otherwise check the database connection; see the messages above. Changed database settings are not" >&2
  echo "ERROR: copied into config/config.php; see 'Docker Build.md' (config:set dbpass ...)." >&2
  exit 1
fi
unset ADMIN_USERNAME ADMIN_PASSWORD ADMIN_NAME ADMIN_EMAIL
if [ "$PANOPTICON_USING_ENV" != "0" ] && [ -f "$PANOPTICON_ROOT_FOLDER/tmp/secret.php" ]
then
  echo "WARNING: The installation secret is only stored in tmp/secret.php, which is lost when the container is" >&2
  echo "WARNING: recreated (API tokens stop working). Set PANOPTICON_SECRET; see 'Docker Build.md'." >&2
fi
export PANOPTICON_FINISHED_SETUP=1

# Install or update the CRON jobs
echo "Installing CRON jobs"
# Replace our own entries (current and former form), keep everything else.
OWN_ENTRY='^\* \* \* \* \* (\. /etc/panopticon-cron\.env; )?/usr/local/bin/php (/var/www/html|/app/public)/cli/panopticon\.php task:run --loop$'
CRONTAB="$(mktemp)"
crontab -u panopticon -l 2>/dev/null | grep -vE "$OWN_ENTRY" > "$CRONTAB"
for (( i=1; i<=${PANOPTICON_CRON_JOBS:-1}; i++ ))
do
  echo "* * * * * . $CRON_ENV; /usr/local/bin/php $PANOPTICON_ROOT_FOLDER/cli/panopticon.php task:run --loop" >> "$CRONTAB"
done
crontab -u panopticon "$CRONTAB"
rm "$CRONTAB"

# Start the CRON daemon
service cron start

if [ -d /app/public ]
then
  echo "Starting Caddy with FrankenPHP"
  # Start FrankenPHP
  su panopticon -c "frankenphp run --config /etc/caddy/Caddyfile"
else
  echo "Starting Apache"
  # Start Apache
  exec apache2-foreground
fi