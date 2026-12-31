import assert from "node:assert/strict";
import {randomUUID} from "node:crypto";
import {once} from "node:events";
import http from "node:http";
import net from "node:net";
import {tmpdir} from "node:os";
import {join} from "node:path";
import test from "node:test";
import {createExecProxy} from "./exec-proxy.mjs";
import {createExecPolicy, parseListingQuery} from "./lib/exec-policy.mjs";

const php = "a".repeat(64);
const db = "b".repeat(64);
const outside = "d".repeat(64);
const execId = "c".repeat(64);

function socketPath()
{
    const name = "panopticon-proxy-" + randomUUID();
    return process.platform === "win32" ? "\\\\.\\pipe\\" + name : join(tmpdir(), name);
}

const label = (service) => ({label: {[`com.docker.compose.service=${service}`]: true}});
const listing = (filters) => "/containers/json?all=1&filters=" + encodeURIComponent(JSON.stringify(filters));

async function request(socket, method, path, body)
{
    const headers = body && {"Content-Length": Buffer.byteLength(body)};
    const req = http.request({socketPath: socket, method, path, headers});
    req.end(body);
    const [response] = await once(req, "response");
    const chunks = [];
    for await (const chunk of response)
    {
        chunks.push(chunk);
    }

    return [response.statusCode, Buffer.concat(chunks).toString()];
}

test("F1: the label filter of the container listing reaches the daemon, so `compose exec php` never gets the db container", async (t) =>
{
    const rows = [
        {Id: php, Labels: {"com.docker.compose.service": "php"}},
        {Id: db, Labels: {"com.docker.compose.service": "db"}},
        {Id: outside, Labels: {"com.docker.compose.service": "php"}},
    ];
    const daemonPath = socketPath();
    const proxyPath = socketPath();
    const seen = [];
    // A daemon that honors the label filter like the real one.
    const daemon = http.createServer((req, res) =>
    {
        seen.push(req.url);
        const url = new URL(req.url, "http://daemon");
        const filters = JSON.parse(url.searchParams.get("filters") ?? "{}");
        const wanted = Object.keys(filters.label ?? {});
        res.end(JSON.stringify(rows.filter((row) => wanted.every((pair) =>
        {
            const [key, value] = pair.split("=");
            return row.Labels[key] === value;
        }))));
    });
    const proxy = createExecProxy({containerIds: [php, db], daemonSocketPath: daemonPath});
    daemon.listen(daemonPath);
    proxy.listen(proxyPath);
    t.after(() => { proxy.close(); daemon.close(); });
    await Promise.all([once(daemon, "listening"), once(proxy, "listening")]);

    assert.deepEqual(await request(proxyPath, "GET", listing(label("php"))), [200, JSON.stringify([rows[0]])]);
    assert.deepEqual(await request(proxyPath, "GET", listing(label("db"))), [200, JSON.stringify([rows[1]])]);
    // The array form of the filter is normalized to the map form for the daemon.
    const arrayForm = "/containers/json?all=1&filters="
        + encodeURIComponent(JSON.stringify({label: ["com.docker.compose.service=php"]}));
    assert.deepEqual(await request(proxyPath, "GET", arrayForm), [200, JSON.stringify([rows[0]])]);
    // Without a filter the answer is still cut down to the allowlist (outside is never visible).
    assert.deepEqual(await request(proxyPath, "GET", "/containers/json?all=1"), [200, JSON.stringify([rows[0], rows[1]])]);
    assert.ok(seen.slice(0, 3).every((url) => url.includes("filters=")), seen.join("\n"));
});

test("F1: only label/name/id filters in the expected form are accepted", () =>
{
    const policy = createExecPolicy([php, db]);
    const denied = [
        "/containers/json?all=1&filters=" + encodeURIComponent(JSON.stringify({status: ["running"]})),
        "/containers/json?all=1&filters=" + encodeURIComponent(JSON.stringify({ancestor: ["x"]})),
        "/containers/json?all=1&filters=" + encodeURIComponent("not json"),
        "/containers/json?all=1&filters=" + encodeURIComponent("[]"),
        "/containers/json?all=1&filters=" + encodeURIComponent(JSON.stringify({label: "a=b"})),
        "/containers/json?all=1&filters=" + encodeURIComponent(JSON.stringify({label: [1]})),
        "/containers/json?all=1&filters=" + encodeURIComponent(JSON.stringify({label: ["a b; rm"]})),
        "/containers/json?all=1&filters=" + encodeURIComponent(JSON.stringify({label: {"a=b": false}})),
        "/containers/json?all=1&filters=" + encodeURIComponent(JSON.stringify({label: []})),
        "/containers/json?all=1&limit=5",
        "/containers/json?all=1&all=0",
        "/containers/json?all=maybe",
        "/containers/json?all=1&filters=%7B&filters=%7B%7D",
    ];
    for (const target of denied)
    {
        assert.equal(policy.permit("GET", target), undefined, target);
    }

    assert.equal(parseListingQuery(undefined), "all=1");
    assert.equal(parseListingQuery("all=0"), "all=0");
    assert.equal(parseListingQuery("all=true"), "all=1");
    assert.match(parseListingQuery("filters=" + encodeURIComponent(JSON.stringify({name: ["lab-php"], id: [php]}))),
        /^all=1&filters=/);
});

function fakeSilentDaemon(daemonPath, afterMs)
{
    const daemon = http.createServer(async (req, res) =>
    {
        for await (const chunk of req) { void chunk; }
        if (req.method === "GET" && req.url === `/exec/${execId}/json`)
        {
            res.end(JSON.stringify({ID: execId, Running: true, ExitCode: 0}));
            return;
        }

        res.writeHead(201).end(JSON.stringify({Id: execId}));
    });
    daemon.on("upgrade", (_req, socket) =>
    {
        socket.on("error", () => {});
        socket.write("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: tcp\r\n\r\n");
        if (afterMs !== undefined)
        {
            setTimeout(() => socket.end("late-output"), afterMs);
        }
    });
    daemon.listen(daemonPath);
    return daemon;
}

async function startAttachedExec(proxyPath)
{
    assert.equal((await request(proxyPath, "POST", `/containers/${php}/exec`, '{"Cmd":["sleep","1"]}'))[0], 201);
    const socket = net.createConnection(proxyPath);
    socket.on("error", () => {});
    const start = '{"Detach":false}';
    let output = "";
    socket.on("data", (chunk) => { output += chunk.toString(); });
    const closed = once(socket, "close");
    socket.write(`POST /exec/${execId}/start HTTP/1.1\r\nHost: local\r\nConnection: Upgrade\r\nUpgrade: tcp\r\n`
        + `Content-Length: ${Buffer.byteLength(start)}\r\n\r\n${start}`);
    return {socket, closed, output: () => output};
}

test("F2: a silent attached exec past the idle timeout ends with a non-zero exit code, never as success", {timeout: 10000}, async (t) =>
{
    const daemonPath = socketPath();
    const proxyPath = socketPath();
    const daemon = fakeSilentDaemon(daemonPath);
    const proxy = createExecProxy({containerIds: [php], daemonSocketPath: daemonPath, idleTimeoutMs: 400});
    proxy.listen(proxyPath);
    t.after(() => { proxy.close(); daemon.close(); });
    await Promise.all([once(daemon, "listening"), once(proxy, "listening")]);

    const started = Date.now();
    const exec = await startAttachedExec(proxyPath);
    await exec.closed;
    const elapsed = Date.now() - started;
    assert.match(exec.output(), /^HTTP\/1\.1 101 /);
    assert.ok(elapsed >= 300 && elapsed < 5000, `closed after ${elapsed} ms`);

    const [status, body] = await request(proxyPath, "GET", `/exec/${execId}/json`);
    assert.equal(status, 200);
    const inspected = JSON.parse(body);
    assert.equal(inspected.Running, false);
    assert.notEqual(inspected.ExitCode, 0);
});

test("F2: silence shorter than the idle timeout does not end the exec; its late output arrives", {timeout: 10000}, async (t) =>
{
    const daemonPath = socketPath();
    const proxyPath = socketPath();
    const daemon = fakeSilentDaemon(daemonPath, 700);
    const proxy = createExecProxy({containerIds: [php], daemonSocketPath: daemonPath, idleTimeoutMs: 3000});
    proxy.listen(proxyPath);
    t.after(() => { proxy.close(); daemon.close(); });
    await Promise.all([once(daemon, "listening"), once(proxy, "listening")]);

    const exec = await startAttachedExec(proxyPath);
    await exec.closed;
    assert.match(exec.output(), /late-output$/);
    // No idle timeout happened: the exec is not marked as failed.
    const [, body] = await request(proxyPath, "GET", `/exec/${execId}/json`);
    assert.equal(JSON.parse(body).ExitCode, 0);
});
