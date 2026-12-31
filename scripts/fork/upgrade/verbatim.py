#!/usr/bin/env python3
"""Run the command blocks of INSTALL.md and UPGRADE.md as written, in an isolated Compose project.

    python verbatim.py --commit=<SHA> --zip=<release ZIP of that SHA> --old-tar=<2.6.0 tree> --work=<new directory>

The commands are taken from the documents; only placeholders are replaced, and every replacement is printed. The
shipped Compose files are used unchanged apart from the port edit which INSTALL.md asks for, plus an override which
closes the network. Needs Docker, git and bash (Git Bash on Windows) and the development image for Composer.
The documents use fixed container names, so no other "panopticon_php" or "panopticon_mysql" may exist.
"""
import argparse
import hashlib
import os
import re
import shutil
import subprocess
import sys
import tarfile
import time

args = argparse.ArgumentParser()
for name in ('commit', 'zip', 'old-tar', 'work'):
    args.add_argument('--' + name, required=True)
args.add_argument('--build-image', default='panopticon-fork-dev:local')
args.add_argument('--parts', default='install,upgrade,zip')
args = args.parse_args()
PARTS = ('install', 'upgrade', 'zip')
if set(args.parts.split(',')) - set(PARTS):
    sys.exit(f'--parts: "{args.parts}" is not a list of {", ".join(PARTS)}')

HERE = os.path.dirname(os.path.abspath(__file__))
REPO = os.path.abspath(os.path.join(HERE, '..', '..', '..'))
WORK = os.path.abspath(args.work).replace('\\', '/')
PREFIX = os.environ.get('PNPT_B3_PREFIX', 'pnpt-u260')
BASH = 'C:/Program Files/Git/bin/bash.exe' if os.name == 'nt' else shutil.which('bash')
ENV = dict(os.environ, MSYS_NO_PATHCONV='1', MSYS2_ARG_CONV_EXCL='*', COMPOSE_PATH_SEPARATOR=';')
PW = 'pnpt-verbatim-7d31c0'
ADMIN_PW = 'Verbatim-Admin passw0rd 7!'
results = []


def note(kind, text):
    results.append(kind)
    print(f'{kind} {text}', flush=True)


def check(text, ok, detail=''):
    note('PASS' if ok else 'FAIL', text + ('' if ok or not detail else f' [{detail.strip()[-600:]}]'))
    return ok


def run(cmd, cwd=None, stdin=None):
    p = subprocess.run([BASH, '-c', cmd], cwd=cwd or WORK, env=ENV, input=(stdin or '').encode(), capture_output=True)
    return p.returncode, (p.stdout + p.stderr).decode('utf-8', 'replace').replace('\r', '')


def must(cmd, **kw):
    """A step of the test itself, not a documented command."""
    rc, out = run(cmd, **kw)
    if rc:
        sys.exit(f'test step failed ({rc}): {cmd}\n{out[-2000:]}')
    return out


# ------------------------------------------------------------------------------------------------ the documents --
def document(name):
    """[(section, label, [commands])] for every bash block; a comment line inside a block starts a new label."""
    text = subprocess.run(['git', '-C', REPO, 'show', f'{args.commit}:docs/fork/release/{name}'], capture_output=True,
                          check=True).stdout.decode('utf-8').replace('\r', '')
    blocks, section, lines, inside, indent = [], '', [], False, 0
    for line in text.split('\n'):
        if not inside and line.startswith('#'):
            section = line.lstrip('# ')
        elif not inside and line.strip() == '```bash':
            inside, indent, lines = True, len(line) - len(line.lstrip()), []
        elif inside and line.strip() == '```':
            inside = False
            label, commands = '', []
            for item in lines:
                if item.startswith('#'):
                    if commands:
                        blocks.append((section, label, commands))
                    label, commands = item.lstrip('# '), []
                elif item:
                    commands.append(item)
            if commands:
                blocks.append((section, label, commands))
        elif inside:
            lines.append(line[indent:])
    return blocks


DOCS = {n: document(n) for n in ('INSTALL.md', 'UPGRADE.md')}
used = set()


def block(doc, section, contains, label=''):
    """The one block of that section whose text contains the string."""
    found = [(i, b) for i, b in enumerate(DOCS[doc]) if b[0] == section and contains in '\n'.join(b[2])
             and b[1].startswith(label)]
    if len(found) != 1:
        sys.exit(f'{doc}: {len(found)} blocks in "{section}" contain "{contains}"')
    used.add((doc, found[0][0]))
    return found[0][1][2]


def literal(doc, commands, cwd=None, subst=(), where=None):
    """Run documented commands one by one; returns their outputs. where: (container, directory)."""
    outputs = []
    for documented in commands:
        cmd = documented
        for old, new in subst:
            if old in cmd:
                note('SUBST', f'{doc}: "{old}" -> "{new}"')
                cmd = cmd.replace(old, new)
        if where:
            rc, out = run(f'docker exec -i -w {where[1]} {where[0]} bash -s', stdin=cmd + '\n')
        else:
            rc, out = run(cmd, cwd=cwd)
        check(f'{doc}: {documented}', rc == 0, out)
        outputs.append(out)
    return outputs


def script(commands, home=None):
    """Lines which share shell variables run in one shell, which stops at the first failure."""
    if home:
        note('EDIT', f'HOME={home} for the backup folders of this test')
        commands = [f'HOME="{home}"', *commands]
    return ['set -e\n' + '\n'.join(commands)]


def dump_completed(output):
    # Anywhere in the output: the warnings of the database clients on stderr follow what tail printed
    return check('INSTALL: the dump ends with "-- Dump completed"',
                 any(line.startswith('-- Dump completed') for line in output.splitlines()), output)


# --------------------------------------------------------------------------------------------------------- data --
def sql(statement):
    """With the application's database user inside the database container (test step, not documented)."""
    return must('docker exec -i panopticon_mysql sh -c \'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" -N -B '
                '"$MYSQL_DATABASE"\'', stdin=statement).replace(
        'mysql: [Warning] Using a password on the command line interface can be insecure.\n', '').strip()


KEPT = ('users', 'groups', 'user_group_map', 'sites', 'mfa', 'passkeys', 'audit_log', 'api_tokens', 'akeeba_common')


def snapshot(query, tables=KEPT):
    present = set(query('SHOW TABLES').split())
    out = {}
    for table in tables:
        if 'pnptc_' + table in present:
            # The last key is the time of the last CRON run: 2.6.0 and the new version both rewrite it every minute.
            where = (" WHERE `key` NOT LIKE 'stats%' AND `key` NOT LIKE 'tasks.%'"
                     " AND `key` <> 'panopticon.task.last.execution'") if table == 'akeeba_common' else ''
            out[table] = query(f'SELECT * FROM pnptc_{table}{where} ORDER BY 1, 2')
    return out


def difference(table, a, b):
    """The rows which differ, without their values: the key, then length and hash of the line before and after."""
    def rows(text):
        out = {}
        for line in text.splitlines():
            out.setdefault(line.split('\t', 1)[0], []).append(line)
        return out

    def digest(lines):
        if lines is None:
            return '-'
        value = '\n'.join(lines)
        return f'{len(value)}:{hashlib.sha256(value.encode()).hexdigest()[:8]}'

    old, new = rows(a or ''), rows(b or '')
    keys = [k for k in sorted(set(old) | set(new)) if old.get(k) != new.get(k)]
    # Only the names of the settings table say something; the ids of other tables can be credentials.
    name = (lambda k: k) if table == 'akeeba_common' else (lambda k: hashlib.sha256(k.encode()).hexdigest()[:8])
    shown = ', '.join(f'{name(k)} {digest(old.get(k))}>{digest(new.get(k))}' for k in keys[:5])
    return f'{table} ({len(keys)} rows: {shown})'


def same(text, a, b, tables=None):
    bad = [t for t in (tables or a) if a.get(t) != b.get(t)]
    check(text, not bad and bool(a.get('users')) and bool(a.get('passkeys')),
          'differs: ' + '; '.join(difference(t, a.get(t), b.get(t)) for t in bad))


def wait_for_push_keys(part):
    """CRON creates the Web Push keys within its first minutes; a snapshot taken before would differ afterwards."""
    found = ''
    for _ in range(60):
        found = sql("SELECT COUNT(*) FROM pnptc_akeeba_common WHERE `key` IN "
                    "('webpush.vapid.public', 'webpush.vapid.private') AND `value` <> ''")
        if found == '2':
            break
        time.sleep(3)
    check(f'{part}: CRON created both Web Push keys before the snapshot', found == '2', f'found {found}')


DATA = ("INSERT INTO pnptc_passkeys (id, user_id, label, credential) VALUES ('pnpt-credential', 'h', 'key', '{}');"
        "INSERT INTO pnptc_audit_log (occurred_on, user_id, ip, action) VALUES ('2026-01-02 03:04:05', NULL, 'AAAA', 'pnpt');"
        "INSERT INTO pnptc_sites (name, url, enabled, config, created_on, created_by) "
        "SELECT 'PNPT site', 'http://pnpt.invalid/api', 0, '{}', NOW(), id FROM pnptc_users LIMIT 1;")


def app(cmd):
    return must('docker exec -i panopticon_php su panopticon -c bash 2>&1',
                stdin=f'cd /var/www/html && php cli/panopticon.php {cmd}\n')


def inphp(script):
    return must('docker exec -i panopticon_php su panopticon -c bash 2>&1', stdin=script + '\n')


def seed_docker():
    app(f"user:add --username=verbatim --password='{ADMIN_PW}' --email=verbatim@example.invalid --name=Verbatim")
    app('token:create --username=verbatim --name=verbatim')
    app('config:set session_timeout 777')
    sql(DATA)
    inphp('cd /var/www/html && echo PNPTDATA > user_code/pnpt-marker.txt && echo PNPTDATA > log/pnpt-keep.log && '
          'mkdir -p cache/extension_install && echo PNPTDATA > cache/extension_install/pnpt.zip')


def marker(path):
    return 'PNPTDATA' in run(f'docker exec panopticon_php cat /var/www/html/{path}')[1]


def setting():
    return '777' in run('docker exec panopticon_php grep session_timeout /var/www/html/config/config.php')[1]


def ready():
    for _ in range(90):
        if run('docker exec panopticon_php curl -sf -o /dev/null http://localhost/index.php')[0] == 0:
            return True
        time.sleep(2)
    print(run('docker logs --tail 40 panopticon_php')[1])
    return False


def version():
    return run('docker exec panopticon_php grep PANOPTICON_VERSION /var/www/html/version.php')[1]


# ------------------------------------------------------------------------------------------------- directories --
def set_env(directory, values):
    path = f'{directory}/.env.docker'
    text = open(path, encoding='utf-8').read()
    for key, value in values.items():
        note('EDIT', f'.env.docker: {key}')
        text, n = re.subn(rf'(?m)^#?\s*{key}=.*$', lambda m: f'{key}="{value}"', text)
        if not n:
            text += f'\n{key}="{value}"\n'
    open(path, 'w', encoding='utf-8', newline='\n').write(text)


def close_network(directory):
    open(f'{directory}/pnpt-override.yml', 'w', newline='\n').write('networks:\n  default:\n    internal: true\n')
    ENV['COMPOSE_FILE'] = 'docker-compose.yml;pnpt-override.yml'


def new_source(directory):
    branch = must(f'git -C "{REPO}" rev-parse --abbrev-ref HEAD'.replace(os.sep, '/'), cwd=WORK).strip()
    literal('INSTALL.md', block('INSTALL.md', 'Docker', 'git clone'), cwd=os.path.dirname(directory),
            subst=[('v3.0.0-beta.1', branch), ('https://github.com/LuGistar/custosio.git', REPO.replace(os.sep, '/')),
                   (' custosio', ' ' + os.path.basename(directory))])
    head = must('git rev-parse HEAD', cwd=directory).strip()
    if head != args.commit:
        sys.exit(f'the clone is at {head}, not at {args.commit}')
    command = block('INSTALL.md', 'Docker', 'composer install')[0]
    note('NOTRUN', f'"{command}" ran inside {args.build_image}: the host has neither PHP nor Composer')
    must(f'docker run --rm --pull never -v "{directory}:/src" -w /src -e NPM_CONFIG_IGNORE_SCRIPTS=true '
         f'{args.build_image} {command} 2>&1')


# ------------------------------------------------------------------------------------- new installation, Docker --
def part_install():
    d = f'{WORK}/{PREFIX}ia'
    new_source(d)
    note('EDIT', 'INSTALL.md Docker step 3: copy .env.docker.dist to .env.docker')
    shutil.copy(f'{d}/.env.docker.dist', f'{d}/.env.docker')
    set_env(d, {'MYSQL_PASSWORD': must('openssl rand -hex 24').strip(), 'ADMIN_PASSWORD': ADMIN_PW,
                'ADMIN_EMAIL': 'admin@example.invalid', 'TZ': 'UTC', 'PANOPTICON_VERSION': '3.0.0-beta.1'})
    note('EDIT', 'INSTALL.md Docker step 4: ports 127.0.0.1:4280:80, second port removed')
    compose = open(f'{d}/docker-compose.yml', encoding='utf-8').read()
    compose = compose.replace('- 4280:80', '- 127.0.0.1:4280:80').replace('      - 4443:443\n', '')
    open(f'{d}/docker-compose.yml', 'w', encoding='utf-8', newline='\n').write(compose)
    close_network(d)

    literal('INSTALL.md', block('INSTALL.md', 'Docker', 'up -d --build'), cwd=d)
    check('INSTALL: the application answers', ready())
    log = run('docker logs panopticon_php')[1]
    check('INSTALL: the log shows "resuming normal operations"', 'resuming normal operations' in log, log)
    check('INSTALL: the image reports 3.0.0-beta.1', '3.0.0-beta.1' in version(), version())
    note('EDIT', 'INSTALL.md Docker step 6: ADMIN_PASSWORD emptied, up -d again')
    set_env(d, {'ADMIN_PASSWORD': ''})
    must('docker compose --env-file .env.docker up -d 2>&1', cwd=d)
    check('INSTALL: the application answers after step 6', ready())
    literal('INSTALL.md', block('INSTALL.md', 'Docker', 'live_site'), cwd=d,
            subst=[('https://your.address', 'https://custosio.example.invalid')])

    # Backup and restore with the documented commands. A first backup before the data exists: the restore below must
    # bring back the second one.
    backup = script(block('INSTALL.md', 'Backup', 'docker exec'), home=WORK)
    # Git Bash cannot set folder permissions on NTFS and reports that as a failure
    nomode = [('mkdir -m 700 ', 'mkdir ')] if os.name == 'nt' else []
    dump_completed(literal('INSTALL.md', backup, cwd=d, subst=nomode)[0])
    seed_docker()
    tables = KEPT + ('mailtemplates',)
    wait_for_push_keys('INSTALL')
    before = snapshot(sql, tables)
    dump = 'From a dump of the database server'
    time.sleep(1)
    dump_completed(literal('INSTALL.md', backup, cwd=d, subst=nomode)[0])
    folders = sorted(n for n in os.listdir(WORK) if re.fullmatch(r'custosio-backup-\d{8}-\d{6}', n))
    check('INSTALL: every backup has its own folder with its dump',
          len(folders) == 2 and all(os.path.isfile(f'{WORK}/{n}/custosio.sql') for n in folders), str(folders))
    literal('INSTALL.md', block('INSTALL.md', 'The backup of the application', 'docker exec', 'Docker'), cwd=d)
    files = run('docker exec panopticon_php ls -l /var/www/html/cache/db_backups')[1]
    check('INSTALL: database:backup wrote a file of the user panopticon', '.sql.gz' in files and 'panopticon' in files, files)

    sql("DELETE FROM pnptc_users WHERE username='verbatim'; DELETE FROM pnptc_passkeys;")
    must('docker exec panopticon_php rm /var/www/html/user_code/pnpt-marker.txt')
    # Each block in its own shell. The chained lines run as written: set -e does not act inside an && chain, so the
    # message at its end is what proves the restore. The copy block gets the folder line of the first block again.
    note('EDIT', f'HOME={WORK} for the backup folders of this test')
    restore = block('INSTALL.md', 'Docker, from a dump of the database server', 'DROP DATABASE')
    named = [('custosio-backup-YYYYMMDD-HHMMSS', folders[-1])]
    out = literal('INSTALL.md', ['\n'.join([f'HOME="{WORK}"', *restore])], cwd=d, subst=named)[0]
    check('INSTALL restore: prints "database restored"', 'database restored' in out.splitlines(), out)
    copy = block('INSTALL.md', 'Docker, from a dump of the database server', 'user_code')
    literal('INSTALL.md', script([restore[0], *copy], home=WORK), cwd=d, subst=named)
    literal('INSTALL.md', block('INSTALL.md', f'Docker, from a dump of the database server', 'start php'), cwd=d)
    check('INSTALL restore: the application answers', ready())
    same('INSTALL restore: the data is back, with passkeys, tokens and audit log', before, snapshot(sql, tables))
    check('INSTALL restore: user_code and settings are back', marker('user_code/pnpt-marker.txt') and setting())
    must('docker compose --env-file .env.docker down -v 2>&1', cwd=d)


# ---------------------------------------------------------------------------------------- upgrade and way back --
def part_upgrade():
    project = f'{PREFIX}v'
    old, new = f'{WORK}/{project}', f'{WORK}/custosio-new'
    os.makedirs(old)
    with tarfile.open(args.old_tar) as t:
        t.extractall(old, filter='tar')
    note('NOTRUN', '2.6.0 installed with its own shipped Compose file from the tag build, not from published images')
    shutil.copy(f'{old}/.env.docker.dist', f'{old}/.env.docker')
    set_env(old, {'MYSQL_PASSWORD': PW, 'ADMIN_PASSWORD': ADMIN_PW, 'TZ': 'UTC', 'ADMIN_EMAIL': 'admin@example.invalid'})
    close_network(old)
    must('docker compose --env-file .env.docker up -d --build 2>&1', cwd=old)
    if not check('2.6.0: the application answers', ready()):
        return
    time.sleep(5)
    seed_docker()
    app('database:backup')
    wait_for_push_keys('UPGRADE')
    before = snapshot(sql)
    subst = [('PROJECT', project), ('OLD_DIRECTORY', old)]

    literal('UPGRADE.md', script(block('UPGRADE.md', 'Before you start', 'mysqldump', 'Docker'), home=WORK), cwd=old)
    last = literal('UPGRADE.md', script(block('UPGRADE.md', 'Before you start', 'tail -n 1'), home=WORK), cwd=old)[0]
    check('UPGRADE: the dump ends with "-- Dump completed"', last.startswith('-- Dump completed'), last)
    literal('UPGRADE.md', block('UPGRADE.md', 'Before you stop the old containers', 'mkdir -p rescue'), cwd=old)
    literal('UPGRADE.md', block('UPGRADE.md', 'Before you stop the old containers', 'docker tag'), cwd=old)
    note('NOTRUN', 'UPGRADE.md environment mode (cat tmp/secret.php): this test uses PANOPTICON_USING_ENV=0')
    stop = literal('UPGRADE.md', block('UPGRADE.md', 'Stop and copy the volumes', 'volume ls'), cwd=old, subst=subst)
    check('UPGRADE: the three volumes are listed',
          all(f'{project}_panopticon_{v}' in stop[-1] for v in ('config', 'usercode', 'mysql')), stop[-1])
    copies = literal('UPGRADE.md', block('UPGRADE.md', 'Stop and copy the volumes', 'volume create'), cwd=old, subst=subst)
    for listing, volume in zip(copies[-3:], ('config', 'usercode', 'mysql')):
        check(f'UPGRADE: the copy of {volume} lists files', len(listing.split()) > 0, listing)

    new_source(new)
    note('EDIT', 'UPGRADE.md step 2: .env.docker copied from the old directory')
    shutil.copy(f'{old}/.env.docker', f'{new}/.env.docker')
    set_env(new, {'PANOPTICON_VERSION': '3.0.0-beta.1'})
    close_network(new)
    literal('UPGRADE.md', block('UPGRADE.md', 'Start the new version', 'up -d --build'), cwd=new, subst=subst)
    if not check('UPGRADE: the new version answers in the same project', ready()):
        return
    literal('UPGRADE.md', block('UPGRADE.md', 'Start the new version', 'restart php'), cwd=new, subst=subst)
    check('UPGRADE: it answers after the restart', ready())
    check('UPGRADE: the image reports 3.0.0-beta.1', '3.0.0-beta.1' in version(), version())
    same('UPGRADE: users, groups, sites, MFA, passkeys, audit log, tokens and state are unchanged', before, snapshot(sql))
    check('UPGRADE: settings, user_code, log and extension packages are kept',
          setting() and marker('user_code/pnpt-marker.txt') and marker('log/pnpt-keep.log')
          and marker('cache/extension_install/pnpt.zip'))

    # Way back
    sql("DELETE FROM pnptc_users WHERE username='verbatim';")
    literal('UPGRADE.md', block('UPGRADE.md', 'Docker', ' down'), cwd=new, subst=subst)
    restored = literal('UPGRADE.md', block('UPGRADE.md', 'Docker', 'find /b'), cwd=new, subst=subst)
    check('UPGRADE back: every volume command prints "restored"', all('restored' in o for o in restored), str(restored))
    close_network(old)
    literal('UPGRADE.md', block('UPGRADE.md', 'Docker', 'up -d --no-build'), cwd=old, subst=subst)
    if not check('UPGRADE back: the old image answers', ready()):
        return
    time.sleep(5)
    literal('UPGRADE.md', block('UPGRADE.md', 'Docker', 'docker cp rescue/log'), cwd=old, subst=subst)
    check('UPGRADE back: the running program is 2.6.0', "'2.6.0'" in version(), version())
    same('UPGRADE back: the data equals the state before the upgrade', before, snapshot(sql))
    check('UPGRADE back: settings, user_code, log and extension packages are back',
          setting() and marker('user_code/pnpt-marker.txt') and marker('log/pnpt-keep.log')
          and marker('cache/extension_install/pnpt.zip'))
    must('docker compose --env-file .env.docker down -v 2>&1', cwd=old)
    run('docker rmi panopticon-before:2.6.0')


# ------------------------------------------------------------------------------------------------- ZIP commands --
def part_zip():
    net, db, host, image = f'{PREFIX}v-zip', f'{PREFIX}v-zipdb', f'{PREFIX}v-ziphost', f'{PREFIX}-ziphost'
    must(f'docker build -t {image} - 2>&1', stdin='FROM php:8.4-cli\n'
         'RUN apt-get update && apt-get install -y --no-install-recommends mariadb-client mariadb-client-compat unzip '
         'libzip-dev && docker-php-ext-install mysqli pdo_mysql zip bcmath\n')
    must(f'docker network create --internal {net}')
    must(f'docker run -d --name {db} --network {net} --network-alias db -e MARIADB_ROOT_PASSWORD=installtest mariadb:11.4')
    must(f'docker run -d --name {host} --network {net} {image} sleep infinity')
    must(f'docker cp "{os.path.abspath(args.zip).replace(os.sep, "/")}" {host}:/tmp/new.zip')
    must(f'docker cp "{os.path.abspath(args.old_tar).replace(os.sep, "/")}" {host}:/tmp/old.tar')

    def inside(cmd, cwd='/srv/app'):
        return must(f'docker exec -i -w {cwd} {host} bash -s 2>&1', stdin='set -e\n' + cmd + '\n')

    def root(statement, base=''):
        return must(f'docker exec -i {db} mariadb -uroot -pinstalltest -N -B {base}', stdin=statement).strip()

    def fresh(name):
        note('EDIT', f'new, empty database {name} created (prose step)')
        root(f'DROP DATABASE IF EXISTS {name}; CREATE DATABASE {name} DEFAULT CHARACTER SET utf8mb4;')

    def use(directory, name):
        note('EDIT', f'config.php: database name {name} (prose step)')
        inside(f"""sed -i "s/\\(\\$dbname = '\\)[^']*'/\\1{name}'/" config.php && grep -q "'{name}'" config.php""", directory)

    def data(name):
        return snapshot(lambda q: root(q, name), KEPT + ('mailtemplates',))

    for _ in range(60):
        if run(f'docker exec {db} mariadb-admin ping -h 127.0.0.1 -uroot -pinstalltest')[0] == 0:
            break
        time.sleep(2)
    root(f"CREATE USER 'pnpt'@'%' IDENTIFIED BY '{PW}'; GRANT ALL ON `pnpt%`.* TO 'pnpt'@'%';")
    client = [('-u USER', '-h db -u pnpt'), ('-p ', f'-p{PW} ')]
    where = lambda d: (host, d)

    # 2.6.0 ZIP installation, upgrade and way back
    fresh('pnpt_old')
    inside('mkdir -p /srv/old && tar -C /srv/old -xf /tmp/old.tar', '/')
    inside(f'php cli/panopticon.php config:create --driver mysqli --host db --user pnpt --password {PW} --name pnpt_old'
           ' --prefix pnptc_ && php cli/panopticon.php database:update'
           f" && php cli/panopticon.php user:create --username=verbatim --password='{ADMIN_PW}'"
           ' --email=verbatim@example.invalid --name=V && php cli/panopticon.php token:create --username=verbatim --name=v',
           '/srv/old')
    root(DATA, 'pnpt_old')
    before = data('pnpt_old')
    literal('UPGRADE.md', block('UPGRADE.md', 'Before you start', 'mysqldump', 'ZIP'), where=where('/srv/old'),
            subst=client + [('DATABASE', 'pnpt_old')])
    fresh('pnpt_new')
    note('EDIT', 'the database of the upgrade is a copy of the old one, so that the way back can be compared')
    inside('mariadb-dump -h db -uroot -pinstalltest pnpt_old | mariadb -h db -uroot -pinstalltest pnpt_new', '/srv')
    inside('mkdir /srv/app && cd /srv/app && unzip -q /tmp/new.zip', '/srv')
    note('EDIT', 'UPGRADE.md ZIP step 4: the listed files copied with cp -a')
    inside('for f in config.php .htaccess user_code log cache/db_backups cache/extension_install tmp/secret.php; do'
           ' [ -e "$f" ] || continue; mkdir -p "/srv/app/$(dirname "$f")"; rm -rf "/srv/app/$f"; cp -a "$f" "/srv/app/$f"; done',
           '/srv/old')
    use('/srv/app', 'pnpt_new')
    literal('UPGRADE.md', block('UPGRADE.md', 'ZIP installation', 'selfupdate:cleanup'), where=where('/srv/app'))
    same('UPGRADE ZIP: users, groups, sites, MFA, passkeys, audit log and tokens are unchanged', before, data('pnpt_new'),
         tables=[t for t in before if t not in ('mailtemplates', 'akeeba_common')])
    fresh('pnpt_back')
    literal('UPGRADE.md', block('UPGRADE.md', 'ZIP installation', 'panopticon-2.6.0.sql'), where=where('/srv/old'),
            subst=client + [('DATABASE', 'pnpt_back')])
    use('/srv/old', 'pnpt_back')
    same('UPGRADE ZIP back: all data is back', before, data('pnpt_back'))
    out = inside('php cli/panopticon.php user:list', '/srv/old')
    check('UPGRADE ZIP back: 2.6.0 lists the user', 'verbatim' in out, out)

    # Backup and restore of the new version
    before = data('pnpt_new')
    inside('echo PNPTZIP > user_code/pnpt-zip.txt')
    dump_completed(literal('INSTALL.md', script(block('INSTALL.md', 'Backup', 'mysqldump -u USER')), where=where('/srv/app'),
                           subst=client + [('DATABASE', 'pnpt_new'), ('/path/to/app', '/srv/app')])[0])
    folder = inside('ls -d "$HOME"/custosio-backup-* | tail -n 1').strip().rsplit('/', 1)[-1]
    literal('INSTALL.md', block('INSTALL.md', 'The backup of the application', 'database:backup', 'ZIP'),
            where=where('/srv/app'))
    backup = inside('ls -t cache/db_backups/*.sql.gz | head -n 1').strip().splitlines()[-1]

    fresh('pnpt_dump')
    section = 'ZIP installation, from a dump of the database server'
    named = [('custosio-backup-YYYYMMDD-HHMMSS', folder)]
    checking = block('INSTALL.md', section, 'echo "dump complete"')
    out = literal('INSTALL.md', ['\n'.join(checking)], where=where('/srv/app'), subst=named)[0]
    check('INSTALL ZIP restore: prints "dump complete"', 'dump complete' in out.splitlines(), out)
    inside('rm user_code/pnpt-zip.txt')
    out = literal('INSTALL.md', ['\n'.join([checking[0], *block('INSTALL.md', section, 'database restored')])],
                  where=where('/srv/app'), subst=client + [('DATABASE', 'pnpt_dump')] + named)[0]
    check('INSTALL ZIP restore: prints "database restored"', 'database restored' in out.splitlines(), out)
    literal('INSTALL.md', script([checking[0], *block('INSTALL.md', section, 'cp -a')]), where=where('/srv/app'),
            subst=named + [('/path/to/app', '/srv/app')])
    check('INSTALL ZIP restore: user_code is back', 'PNPTZIP' in inside('cat user_code/pnpt-zip.txt'))
    use('/srv/app', 'pnpt_dump')
    same('INSTALL ZIP restore of the dump: all data is back', before, data('pnpt_dump'))

    fresh('pnpt_app')
    use('/srv/app', 'pnpt_app')
    literal('INSTALL.md', block('INSTALL.md', 'From a file of `database:backup`', 'gunzip'), where=where('/srv/app'),
            subst=client + [('DATABASE', 'pnpt_app'), ('backup.sql.gz', backup)])
    after = data('pnpt_app')
    bad = [t for t in ('users', 'groups', 'sites', 'mfa', 'mailtemplates') if before.get(t) != after.get(t)]
    check('INSTALL ZIP restore of database:backup: users, groups, sites, MFA and mail templates are back',
          not bad and bool(after.get('users')), 'differs: ' + ', '.join(bad))
    check('INSTALL ZIP restore of database:backup: passkeys and tokens are not in it, as documented',
          not after.get('passkeys') and not after.get('api_tokens'))


# ------------------------------------------------------------------------------------------------------ run --
for name in ('panopticon_php', 'panopticon_mysql', f'{PREFIX}v-zipdb', f'{PREFIX}v-ziphost'):
    if run(f'docker inspect {name}', cwd=REPO)[0] == 0:
        sys.exit(f'a container {name} exists already; this test would take its place')
if run(f'docker volume ls -q --filter name={PREFIX}v_ --filter name={PREFIX}ia_', cwd=REPO)[1].strip():
    sys.exit('volumes of an earlier run exist')
if run('docker image inspect panopticon-before:2.6.0', cwd=REPO)[0] == 0:
    sys.exit('an image panopticon-before:2.6.0 exists already')
if shutil.disk_usage('C:/' if os.name == 'nt' else '/').free < 8 * 2 ** 30:
    sys.exit('less than 8 GB free')
os.makedirs(WORK)


def cleanup():
    for project in (f'{PREFIX}v', f'{PREFIX}ia'):
        for kind, listing, remove in (('container', 'docker ps -aq --filter label=com.docker.compose.project=' + project,
                                       'docker rm -f'),
                                      ('volume', f'docker volume ls -q --filter name={project}_', 'docker volume rm')):
            found = run(listing)[1].split()
            if found:
                run(f'{remove} {" ".join(found)}')
        run(f'docker network rm {project}_default')
    run(f'docker rm -f -v {PREFIX}v-zipdb {PREFIX}v-ziphost; docker network rm {PREFIX}v-zip')


try:
    for part, function in (('install', part_install), ('upgrade', part_upgrade), ('zip', part_zip)):
        if part in args.parts.split(','):
            print(f'=================== {part}', flush=True)
            function()
finally:
    cleanup()
    if args.parts == 'install,upgrade,zip':
        for document_name, blocks in DOCS.items():
            for i, (section, label, commands) in enumerate(blocks):
                if (document_name, i) not in used:
                    note('NOTRUN', f'{document_name}, "{section}": {" ; ".join(commands)}')
    print(f'PASS {results.count("PASS")}, FAIL {results.count("FAIL")}, NOTRUN {results.count("NOTRUN")}')
sys.exit(1 if 'FAIL' in results else 0)
