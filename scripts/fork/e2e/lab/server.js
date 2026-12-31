// The only "outside world" of the lab: serves /srv/www/<host>/<path> over HTTPS and logs every request.
// A file /srv/control/<host> containing "503" (server error) or "reset" (connection dropped) simulates an outage;
// "redirect https://other.host" sends every request on to the same path there.
// other.lab is a third party: the headers of everything it receives are logged.
'use strict';
const https = require('https');
const fs = require('fs');
const path = require('path');

const read = (f) => { try { return fs.readFileSync(f); } catch (e) { return null; } };

https.createServer({key: read('/srv/tls/lab.key'), cert: read('/srv/tls/lab.crt')}, (req, res) => {
	const host = String(req.headers.host || '').split(':')[0].replace(/[^a-z0-9.-]/gi, '');
	const url = path.posix.normalize((req.url || '/').split('?')[0]);
	const mode = String(read('/srv/control/' + host) || '').trim();
	const log = (status) => console.log(`REQ ${host} ${req.method} ${url} ${status}`);

	if (host === 'other.lab') {
		console.log(`HDR ${host} ${req.method} ${url} ${JSON.stringify(req.headers)}`);
	}

	if (mode.startsWith('redirect ')) {
		log(301);
		res.writeHead(301, {'Location': mode.slice(9) + req.url, 'Content-Length': 0});
		res.end();
		return;
	}

	if (mode === 'reset') {
		log('reset');
		req.socket.destroy();
		return;
	}

	const body = mode === '503' ? null : read(path.join('/srv/www', host, url));
	const status = mode === '503' ? 503 : (body === null ? 404 : 200);
	log(status);
	res.writeHead(status, {'Content-Length': body === null ? 0 : body.length, 'Cache-Control': 'no-store'});
	res.end(body === null || req.method === 'HEAD' ? undefined : body);
}).listen(443, '0.0.0.0', () => console.log('lab server ready'));
