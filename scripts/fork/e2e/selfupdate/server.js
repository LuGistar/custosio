// The two HTTPS hosts of the lab. updates.lab serves the signed update information and redirects package requests
// to downloads.lab, which serves the files. Every request is logged. Flag files in /feed provoke faults.
'use strict';
const fs = require('fs');
const https = require('https');

const options = {key: fs.readFileSync('/tls/server.key'), cert: fs.readFileSync('/tls/server.crt')};

https.createServer(options, (request, response) => {
	const host = (request.headers.host || '').split(':')[0];
	const url = request.url.split('?')[0];
	let status = 404, match;

	const send = (code, headers, body) => {
		status = code;
		response.writeHead(code, headers);
		response.end(body);
		console.log(`${host} ${url} ${status}`);
	};

	if (host === 'updates.lab' && (match = url.match(/^\/panopticon\/((?:keys|update)\.json(\.minisig)?)$/))) {
		const file = `/feed/${match[1]}`;

		// The initial API probe runs before the first publication.
		try {
			return send(200, {'Cache-Control': 'no-store'}, fs.readFileSync(file));
		} catch (error) {
			if (error.code === 'ENOENT') return send(404, {}, '');
			throw error;
		}
	}

	if (host === 'updates.lab' && (match = url.match(/^\/download\/([\w.-]+\.zip)$/))) {
		return send(302, {Location: `https://downloads.lab/files/${match[1]}`}, '');
	}

	if (host === 'downloads.lab' && (match = url.match(/^\/files\/([\w.-]+\.zip)$/))) {
		const body = fs.readFileSync(`/feed/pkg/${match[1]}`);

		if (fs.existsSync('/feed/tamper')) {
			// Same size, other bytes.
			const at = Math.floor(body.length / 2);
			for (let i = at; i < at + 16; i++) body[i] ^= 0xff;
		}

		if (fs.existsSync('/feed/abort')) {
			response.writeHead(200, {'Content-Length': body.length});
			response.write(body.subarray(0, body.length >> 1), () => setTimeout(() => response.destroy(), 200));
			return console.log(`${host} ${url} aborted`);
		}

		return send(200, {'Content-Type': 'application/zip', 'Content-Length': body.length}, body);
	}

	send(404, {}, '');
}).listen(443, () => console.log('listening'));
