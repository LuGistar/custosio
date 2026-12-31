import assert from "node:assert/strict";
import {randomUUID} from "node:crypto";
import {once} from "node:events";
import http from "node:http";
import net from "node:net";
import {tmpdir} from "node:os";
import {join} from "node:path";
import test from "node:test";
import {createExecProxy} from "./exec-proxy.mjs";

function socketPath()
{
    const name = "panopticon-proxy-" + randomUUID();
    return process.platform === "win32" ? "\\\\.\\pipe\\" + name : join(tmpdir(), name);
}

test("proxy HTTP transport negotiates API, scopes the listing and relays exec stdin", {timeout: 5000}, async (t) =>
{
    const lab = "a".repeat(64);
    const unrelated = "b".repeat(64);
    const execId = "c".repeat(64);
    const seen = [];
    const daemonPath = socketPath();
    const proxyPath = socketPath();
    const daemon = http.createServer(async (req, res) =>
    {
        seen.push(req.url);
        if (req.method === "HEAD" && req.url === "/_ping")
        {
            res.writeHead(200, {"API-Version": "1.47"}).end();
            return;
        }
        if (req.url === "/containers/json?all=1")
        {
            res.end(JSON.stringify([{Id: unrelated}, {Id: lab}]));
            return;
        }

        for await (const chunk of req)
        {
            assert.equal(JSON.parse(chunk).Privileged, false);
        }

        res.writeHead(201).end(JSON.stringify({Id: execId}));
    });
    daemon.on("upgrade", (_req, socket, head) =>
    {
        socket.allowHalfOpen = true;
        assert.deepEqual(JSON.parse(head.toString()), {Detach: false});
        socket.write("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: tcp\r\n\r\n");
        let input = "";
        socket.on("data", (chunk) =>
        {
            input += chunk.toString();
            if (process.platform === "win32" && input === "fixture config")
            {
                socket.end("received:" + input);
            }
        });
        if (process.platform !== "win32")
        {
            socket.on("end", () => socket.end("received:" + input));
        }
    });
    const proxy = createExecProxy({containerIds: [lab], daemonSocketPath: daemonPath});
    daemon.listen(daemonPath);
    proxy.listen(proxyPath);
    t.after(() => { proxy.close(); daemon.close(); });
    await Promise.all([once(daemon, "listening"), once(proxy, "listening")]);

    async function request(method, path, body)
    {
        const headers = body && {"Content-Length": Buffer.byteLength(body)};
        const req = http.request({socketPath: proxyPath, method, path, headers});
        req.end(body);
        const [response] = await once(req, "response");
        const chunks = [];
        for await (const chunk of response)
        {
            chunks.push(chunk);
        }

        return [response.statusCode, Buffer.concat(chunks).toString()];
    }

    assert.deepEqual(await request("HEAD", "/_ping"), [200, ""]);
    assert.deepEqual(await request("GET", "/containers/json"), [200, JSON.stringify([{Id: lab}])]);
    assert.deepEqual(await request("GET", `/containers/${unrelated}/json`), [403, ""]);
    assert.deepEqual(await request("POST", `/containers/${lab}/exec`, '{"Cmd":["cat"],"Privileged":true}'), [400, ""]);
    assert.deepEqual(await request("POST", `/containers/${lab}/exec`, '{"Cmd":["cat"],"Privileged":false}'),
        [201, JSON.stringify({Id: execId})]);
    assert.deepEqual(seen, ["/_ping", "/containers/json?all=1", `/containers/${lab}/exec`]);

    const socket = net.createConnection(proxyPath);
    const ended = once(socket, "end");
    const start = '{"Detach":false}';
    let output = "";
    socket.on("data", (chunk) =>
    {
        output += chunk.toString();
        if (output.endsWith("\r\n\r\n") && socket.writable)
        {
            if (process.platform === "win32")
            {
                socket.write("fixture config");
            }
            else
            {
                socket.end("fixture config");
            }
        }
    });
    socket.write(`POST /exec/${execId}/start HTTP/1.1\r\nHost: local\r\nConnection: Upgrade\r\nUpgrade: tcp\r\n`
        + `Content-Length: ${Buffer.byteLength(start)}\r\n\r\n${start}`);
    await ended;
    assert.match(output, /^HTTP\/1\.1 101 /);
    assert.match(output, /received:fixture config$/);
});
