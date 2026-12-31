const ID = /^[0-9a-f]{64}$/;
const ROUTE = /^(\/v1\.\d{1,3})?(\/[a-z0-9_/.]+)(?:\?([^#]*))?$/;

const FILTER_KEYS = new Set(["label", "name", "id"]);
const FILTER_VALUE = /^[A-Za-z0-9_.\/:=,@+-]{1,256}$/;

/**
 * Validates the query of the container listing and returns the normalized query string for the daemon, or undefined.
 *
 * Only `all` and `filters` are accepted. `filters` may only use the label, name and id keys; each value must be a
 * short plain string. Both JSON shapes of the Docker clients are understood ({"label":["a=b"]} and
 * {"label":{"a=b":true}}). The result is always sent to the daemon in the map form that every daemon version accepts.
 * The proxy additionally cuts the answer down to the allowed container IDs, so a filter can only narrow the result.
 */
export function parseListingQuery(query)
{
    let all = "1";
    let allSeen = false;
    let filters;

    for (const pair of (query ?? "").split("&").filter((part) => part !== ""))
    {
        const separator = pair.indexOf("=");
        const key = separator < 0 ? pair : pair.slice(0, separator);
        let value;

        try
        {
            value = separator < 0 ? "" : decodeURIComponent(pair.slice(separator + 1));
        }
        catch
        {
            return;
        }

        if (key === "all" && ["0", "1", "true", "false"].includes(value) && !allSeen)
        {
            allSeen = true;
            all = value === "1" || value === "true" ? "1" : "0";
        }
        else if (key === "filters" && filters === undefined)
        {
            filters = value;
        }
        else
        {
            return;
        }
    }

    if (filters === undefined)
    {
        return "all=" + all;
    }

    let parsed;

    try
    {
        parsed = JSON.parse(filters);
    }
    catch
    {
        return;
    }

    if (parsed === null || typeof parsed !== "object" || Array.isArray(parsed))
    {
        return;
    }

    const normalized = {};
    let count = 0;

    for (const [name, spec] of Object.entries(parsed))
    {
        let values;

        if (Array.isArray(spec))
        {
            values = spec;
        }
        else if (spec !== null && typeof spec === "object"
            && Object.values(spec).every((flag) => flag === true))
        {
            values = Object.keys(spec);
        }

        if (!FILTER_KEYS.has(name) || !Array.isArray(values) || values.length === 0
            || !values.every((value) => typeof value === "string" && FILTER_VALUE.test(value)))
        {
            return;
        }

        count += values.length;
        normalized[name] = Object.fromEntries(values.map((value) => [value, true]));
    }

    if (count === 0 || count > 16)
    {
        return;
    }

    return "all=" + all + "&filters=" + encodeURIComponent(JSON.stringify(normalized));
}

export function createExecPolicy(containerIds)
{
    const allowed = new Set(containerIds);
    const execs = new Set();

    if (allowed.size === 0 || ![...allowed].every((id) => typeof id === "string" && ID.test(id)))
    {
        throw new Error("Exec proxy requires full lab container IDs");
    }

    return {
        permit(method, target)
        {
            const match = ROUTE.exec(target);

            if (!match)
            {
                return;
            }

            const [, prefix = "", path, query] = match;
            const upstream = prefix + path;

            if (query === undefined && (method === "GET" && ["/_ping", "/version"].includes(path)
                || method === "HEAD" && path === "/_ping"))
            {
                return {upstream};
            }

            if (method === "GET" && path === "/containers/json")
            {
                const listing = parseListingQuery(query);

                if (listing === undefined)
                {
                    return;
                }

                return {upstream: prefix + "/containers/json?" + listing, filterContainers: allowed};
            }

            const container = /^\/containers\/([0-9a-f]{64})\/(json|exec)$/.exec(path);

            if (query === undefined && container && allowed.has(container[1]))
            {
                if (method === "GET" && container[2] === "json")
                {
                    return {upstream};
                }

                if (method === "POST" && container[2] === "exec")
                {
                    return {upstream, createExec: true};
                }
            }

            const exec = /^\/exec\/([0-9a-f]{64})\/(start|resize|json)$/.exec(path);

            if (!exec || !execs.has(exec[1]))
            {
                return;
            }

            if (query === undefined && (method === "GET" && exec[2] === "json"
                || method === "POST" && exec[2] === "start"))
            {
                return {upstream, startExec: exec[2] === "start", execId: exec[1], inspectExec: exec[2] === "json"};
            }

            if (method === "POST" && exec[2] === "resize" && /^h=\d{1,5}&w=\d{1,5}$/.test(query ?? ""))
            {
                return {upstream: upstream + "?" + query};
            }
        },
        recordCreatedExec(id)
        {
            if (typeof id !== "string" || !ID.test(id) || execs.size >= 4096)
            {
                throw new Error("Invalid exec ID or per-run limit reached");
            }

            execs.add(id);
        },
    };
}

export function execOptions(body, keys)
{
    if (body === null || typeof body !== "object" || Array.isArray(body))
    {
        throw new Error("Exec options must be a JSON object");
    }

    const clean = {};

    for (const [key, value] of Object.entries(body))
    {
        if (!keys.has(key) || !keys.get(key)(value))
        {
            throw new Error("Unsupported exec option");
        }

        clean[key] = value;
    }

    return clean;
}

const boolean = (value) => typeof value === "boolean";
export const CREATE_OPTIONS = new Map([
    ["AttachStdin", boolean],
    ["AttachStdout", boolean],
    ["AttachStderr", boolean],
    ["Tty", (value) => value === false],
    ["Privileged", (value) => value === false],
    ["Cmd", (value) => Array.isArray(value) && value.length > 0 && value.every((arg) => typeof arg === "string")],
    ["User", (value) => ["", "root", "www-data"].includes(value)],
    ["Env", (value) => value === null || Array.isArray(value) && value.length === 0],
    ["WorkingDir", (value) => ["", "/var/www/html"].includes(value)],
    ["DetachKeys", (value) => value === ""],
    ["ConsoleSize", (value) => value === null],
    // Docker Compose 5.x adds "Detach":false to the create body (ignored by the daemon); true stays refused.
    ["Detach", (value) => value === false],
]);

export const START_OPTIONS = new Map([
    ["Detach", boolean],
    ["Tty", (value) => value === false],
    ["ConsoleSize", (value) => value === null],
]);
