// Static HTTPS stub for https://endoflife.date/api/{php,wordpress}.json (P01-02b).
// Runs ONLY inside the isolated compose network (no egress) under the network alias "endoflife.date".
// It serves frozen fixture files from ./fixtures; it never contacts any other host.
'use strict';
const https = require('https');
const fs = require('fs');
const path = require('path');

const certDir = process.env.STUB_CERT_DIR || '/certs';
const fixtures = path.join(__dirname, 'fixtures');
const routes = {
	'/api/php.json': 'php.json',
	'/api/wordpress.json': 'wordpress.json',
	'/healthz': null,
};

const server = https.createServer({
	key: fs.readFileSync(path.join(certDir, 'stub.key')),
	cert: fs.readFileSync(path.join(certDir, 'stub.crt')),
}, (req, res) => {
	const url = (req.url || '').split('?')[0];
	console.log(new Date().toISOString(), req.method, req.headers.host, url);
	if (!(url in routes)) {
		res.writeHead(404, {'Content-Type': 'text/plain'});
		res.end('not found\n');
		return;
	}
	if (routes[url] === null) {
		res.writeHead(200, {'Content-Type': 'text/plain'});
		res.end('ok\n');
		return;
	}
	const body = fs.readFileSync(path.join(fixtures, routes[url]));
	res.writeHead(200, {'Content-Type': 'application/json', 'Cache-Control': 'max-age=3600'});
	res.end(body);
});

server.listen(443, '0.0.0.0', () => console.log('endoflife.date stub listening on 443'));
