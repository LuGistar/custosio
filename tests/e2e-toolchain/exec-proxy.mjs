import http from "node:http";
import {pathToFileURL} from "node:url";
import {createExecPolicy, CREATE_OPTIONS, execOptions, START_OPTIONS} from "./lib/exec-policy.mjs";

const REQUEST_LIMIT = 64 * 1024;
const RESPONSE_LIMIT = 4 * 1024 * 1024;
// An attached exec may legitimately stay silent for a long time (a long-running command without output). It is only
// ended after this much inactivity on the stream, and then it is reported as FAILED (exit code TIMEOUT_EXIT_CODE).
const DEFAULT_IDLE_TIMEOUT_MS = 15 * 60 * 1000;
const TIMEOUT_EXIT_CODE = 124;

function dockerRequest(socketPath, method, path, body, upgrade = false)
{
    const headers = body === undefined ? {} : {
        "Content-Type": "application/json",
        "Content-Length": Buffer.byteLength(body),
    };

    if (upgrade)
    {
        headers.Connection = "Upgrade";
        headers.Upgrade = "tcp";
    }

    return http.request({socketPath, method, path, headers});
}

async function readBody(stream, limit)
{
    const parts = [];
    let size = 0;

    for await (const part of stream)
    {
        size += part.length;

        if (size > limit)
        {
            throw new Error("Body exceeds limit");
        }

        parts.push(part);
    }

    return Buffer.concat(parts);
}

function normalizeBody(bytes, route, upgrading)
{
    const options = execOptions(JSON.parse(bytes.toString("utf8")), route.createExec ? CREATE_OPTIONS : START_OPTIONS);

    if (route.createExec && !options.Cmd || route.startExec && options.Detach === upgrading)
    {
        throw new Error("Invalid exec body");
    }

    if (route.startExec)
    {
        options.Detach = !upgrading;
    }

    return JSON.stringify(options);
}

function contentLength(req)
{
    const length = req.headers["content-length"];

    if (req.headers["transfer-encoding"] || !/^\d{1,5}$/.test(length ?? "") || Number(length) > REQUEST_LIMIT)
    {
        throw new Error("Expected bounded Content-Length");
    }

    return Number(length);
}

function readUpgradeBody(socket, head, length)
{
    return new Promise((resolve, reject) =>
    {
        function receive(chunk)
        {
            head = Buffer.concat([head, chunk]);
            if (head.length > 2 * REQUEST_LIMIT)
            {
                socket.destroy();
                return;
            }

            if (head.length >= length)
            {
                socket.pause();
                socket.off("data", receive);
                socket.off("error", reject);
                socket.off("end", ended);
                socket.off("close", ended);
                resolve([head.subarray(0, length), head.subarray(length)]);
            }
        }

        function ended()
        {
            reject(new Error("Incomplete exec body"));
        }

        socket.on("data", receive);
        socket.once("error", reject);
        socket.once("end", ended);
        socket.once("close", ended);
        receive(Buffer.alloc(0));
    });
}

export function createExecProxy({containerIds, daemonSocketPath, idleTimeoutMs = DEFAULT_IDLE_TIMEOUT_MS})
{
    const policy = createExecPolicy(containerIds);
    // Exec IDs whose attached stream was cut by the idle timeout. Inspecting them reports a failure, never a success.
    const timedOut = new Set();
    const server = http.createServer({requestTimeout: 30000, connectionsCheckingInterval: 1000}, async (req, res) =>
    {
        const route = policy.permit(req.method, req.url);

        if (!route)
        {
            res.writeHead(403).end();
            return;
        }

        try
        {
            const needsBody = route.createExec || route.startExec;
            let body;

            if (needsBody)
            {
                const length = contentLength(req);
                const bytes = await readBody(req, length);
                body = normalizeBody(bytes, route, false);
            }
            else if (req.headers["transfer-encoding"] || Number(req.headers["content-length"] ?? 0) !== 0)
            {
                res.writeHead(400).end();
                return;
            }

            const upstream = dockerRequest(daemonSocketPath, req.method, route.upstream, body);
            res.once("close", () => upstream.destroy());
            upstream.setTimeout(30000, () => upstream.destroy());
            upstream.on("error", () => res.writeHead(502).end());
            upstream.on("response", async (response) =>
            {
                try
                {
                    let output = await readBody(response, RESPONSE_LIMIT);

                    if (response.statusCode >= 200 && response.statusCode < 300)
                    {
                        if (route.filterContainers)
                        {
                            const rows = JSON.parse(output.toString("utf8"));
                            output = JSON.stringify(rows.filter((row) => route.filterContainers.has(row.Id)));
                        }
                        else if (route.createExec)
                        {
                            policy.recordCreatedExec(JSON.parse(output.toString("utf8")).Id);
                        }
                        else if (route.inspectExec && timedOut.has(route.execId))
                        {
                            output = JSON.stringify({
                                ...JSON.parse(output.toString("utf8")), Running: false, ExitCode: TIMEOUT_EXIT_CODE,
                            });
                        }
                    }

                    res.writeHead(response.statusCode, {
                        "Content-Type": response.headers["content-type"] ?? "application/json",
                        ...(response.headers["api-version"] && {"API-Version": response.headers["api-version"]}),
                    }).end(output);
                }
                catch
                {
                    res.writeHead(502).end();
                }
            });
            upstream.end(body);
        }
        catch
        {
            res.writeHead(400).end();
        }
    });

    server.on("upgrade", async (req, socket, head) =>
    {
        const route = policy.permit(req.method, req.url);
        const reject = (status) => socket.end(`HTTP/1.1 ${status}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n`);
        socket.allowHalfOpen = true;
        socket.on("error", () => socket.destroy());
        socket.setTimeout(30000, () => socket.destroy());

        if (!route?.startExec || req.headers.upgrade?.toLowerCase() !== "tcp")
        {
            reject("403 Forbidden");
            return;
        }

        try
        {
            const [bytes, input] = await readUpgradeBody(socket, head, contentLength(req));
            const body = normalizeBody(bytes, route, true);
            const upstream = dockerRequest(daemonSocketPath, "POST", route.upstream, body, true);
            socket.once("close", () => upstream.destroy());
            upstream.setTimeout(30000, () => upstream.destroy());
            upstream.on("error", () => reject("502 Bad Gateway"));
            upstream.on("response", (response) =>
            {
                response.resume();
                reject("502 Bad Gateway");
            });
            upstream.on("upgrade", (response, daemonSocket, output) =>
            {
                socket.once("close", () => daemonSocket.destroy());
                daemonSocket.once("error", () => socket.destroy());
                daemonSocket.once("close", () => socket.end());
                daemonSocket.allowHalfOpen = true;
                // The daemon stream may stay silent for a long time: drop the 30 s request timeouts of the
                // negotiation phase and apply the (configurable) idle timeout to the attached stream instead.
                upstream.setTimeout(0);
                daemonSocket.setTimeout(0);
                socket.setTimeout(0);
                const idle = () =>
                {
                    timedOut.add(route.execId);
                    socket.destroy();
                    daemonSocket.destroy();
                };
                socket.setTimeout(idleTimeoutMs, idle);
                daemonSocket.setTimeout(idleTimeoutMs, idle);
                socket.write("HTTP/1.1 101 Switching Protocols\r\nConnection: Upgrade\r\nUpgrade: tcp\r\n\r\n");
                socket.write(output);
                daemonSocket.write(input);
                socket.pipe(daemonSocket).pipe(socket);
                socket.resume();
            });
            upstream.end(body);
        }
        catch
        {
            reject("400 Bad Request");
        }
    });


    return server;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href)
{
    const server = createExecProxy({
        containerIds: (process.env.LAB_CONTAINER_IDS ?? "").split(","),
        daemonSocketPath: "/var/run/docker.sock",
    });
    process.umask(0o077);
    server.listen("/rpc/docker.sock");
}