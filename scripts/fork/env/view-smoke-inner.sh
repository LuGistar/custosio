#!/bin/sh
# Runs inside the dev container: sets up the throw-away instance, starts a web server and calls every view.
set -e
cd /work
cp .env.test /tmp/env.test.bak
trap 'cp /tmp/env.test.bak /work/.env.test' EXIT
cat >> .env.test <<'EOT'
PANOPTICON_LIVE_SITE=http://127.0.0.1:8080
PANOPTICON_FINISHED_SETUP=1
PANOPTICON_CAPTCHA_PROVIDER=none
PANOPTICON_PASSWORD_HIBP=0
EOT
export PANOPTICON_ENVIRONMENT=test
php cli/panopticon.php database:update >/dev/null
for name in smokeadmin smokeuser; do
	php cli/panopticon.php user:create --username="$name" --password='Qw8!zk4#Vn2@pL7$rTx9' \
		--email="$name@example.test" --name="$name" >/dev/null
done
# user:create makes Super Users; the second account is an ordinary one.
php -r '$db = new mysqli("db", "panopticon_test", "throwaway-test-pw", "panopticon_test");
$db->query("UPDATE pnptctest_users SET parameters = \x27{}\x27 WHERE username = \x27smokeuser\x27");'
php -S 127.0.0.1:8080 -t /work >/tmp/server.log 2>&1 &
SERVER=$!
sleep 1
RC=0
php scripts/fork/env/view-smoke.php || RC=$?
kill $SERVER
exit $RC
