import assert from "node:assert/strict";
import {EventEmitter} from "node:events";
import test from "node:test";
import {createExecPolicy, CREATE_OPTIONS, execOptions, START_OPTIONS} from "./lib/exec-policy.mjs";
import {collectPageProblems, PHP_ERROR_PATTERN} from "./lib/page-problems.mjs";

test("the observer detects runtime, console, transport and subresource HTTP failures", () =>
{
    const page = new EventEmitter();
    const observer = collectPageProblems(page);
    const response = (type) => ({status: () => 500, request: () => ({resourceType: () => type}), url: () => "url"});

    page.emit("pageerror", new Error("runtime"));
    page.emit("console", {type: () => "error", text: () => "console"});
    page.emit("requestfailed", {failure: () => ({errorText: "net::ERR_FAILED"}), url: () => "url"});
    page.emit("response", response("document"));
    page.emit("response", response("xhr"));

    assert.deepEqual(observer.take(), [
        "pageerror: runtime", "console.error: console", "net::ERR_FAILED: url", "HTTP 500: url",
    ]);
    assert.deepEqual(observer.take(), []);
    assert.match("<b>Fatal error</b>: details", PHP_ERROR_PATTERN);
});

test("daemon routes are limited to full lab container IDs and recorded exec IDs", () =>
{
    const lab = "a".repeat(64);
    const outside = "b".repeat(64);
    const exec = "c".repeat(64);
    const policy = createExecPolicy([lab]);

    assert.equal(policy.permit("POST", `/v1.47/containers/${lab}/exec`).createExec, true);
    assert.deepEqual([...policy.permit("GET", "/containers/json?all=1").filterContainers], [lab]);
    assert.equal(policy.permit("POST", `/exec/${exec}/start`), undefined);
    policy.recordCreatedExec(exec);
    assert.equal(policy.permit("POST", `/exec/${exec}/start`).startExec, true);
    const denied = [
        ["POST", "/containers/create"],
        ["GET", "/images/json"],
        ["GET", `/containers/${outside}/json`],
        ["POST", `/containers/${outside}/exec`],
        ["POST", `/containers/${lab.slice(0, 12)}/exec`],
        ["POST", `/containers/${lab}/exec?privileged=true`],
        ["POST", `/containers/%61${lab.slice(1)}/exec`],
        ["POST", `/exec/${outside}/start`],
        ["POST", `/exec/${exec}/resize?h=3&w=5&other=1`],
    ];
    for (const [method, target] of denied)
    {
        assert.equal(policy.permit(method, target), undefined, target);
    }
});

test("exec bodies preserve fixture options and reject extra authority", () =>
{
    const create = {AttachStdin: true, Cmd: ["cat"], User: "root", Privileged: false, Tty: false};
    assert.deepEqual(execOptions(create, CREATE_OPTIONS), create);
    assert.throws(() => execOptions({...create, Privileged: true}, CREATE_OPTIONS));
    assert.throws(() => execOptions({...create, privileged: true}, CREATE_OPTIONS));
    assert.throws(() => execOptions({...create, WorkingDir: "/host"}, CREATE_OPTIONS));
    // Body of "docker compose exec -T" as sent by Compose v5.0.1 (captured against a real daemon).
    const compose = {User: "", Privileged: false, Tty: false, AttachStdin: true, AttachStderr: true, AttachStdout: true, DetachKeys: "", Env: null, WorkingDir: "", Cmd: ["sh", "-c", "true"], Detach: false};
    assert.deepEqual(execOptions(compose, CREATE_OPTIONS), compose);
    assert.deepEqual(execOptions({Detach: false, Tty: false}, START_OPTIONS), {Detach: false, Tty: false});
    assert.throws(() => execOptions({...compose, Detach: true}, CREATE_OPTIONS));
    assert.throws(() => execOptions({Tty: true}, START_OPTIONS));
    assert.throws(() => execOptions({Cmd: ["cat"]}, START_OPTIONS));
});

test("F3: Windows host paths compare independently of drive letter and path case", async () =>
{
    const {normalizeHostPath} = await import("./lib/host-path.mjs");
    const same = [
        ["/run/desktop/mnt/host/s/projects/panopticon/tests/browser/docker/e2e.ini", "S:/projects/panopticon/tests/browser/docker/e2e.ini"],
        ["s:\\projects\\Panopticon\\x.zip", "S:/projects/panopticon/x.zip"],
        ["/run/desktop/mnt/host/c/Users/x/p.zip", "C:/users/X/p.zip"],
    ];
    for (const [reported, expected] of same)
    {
        assert.equal(normalizeHostPath(reported), normalizeHostPath(expected), reported);
    }

    // Other drive or other file stays different; POSIX paths remain case-sensitive.
    assert.notEqual(normalizeHostPath("s:/a/b.zip"), normalizeHostPath("t:/a/b.zip"));
    assert.notEqual(normalizeHostPath("s:/a/b.zip"), normalizeHostPath("S:/a/c.zip"));
    assert.notEqual(normalizeHostPath("/tmp/A.zip"), normalizeHostPath("/tmp/a.zip"));
    assert.equal(normalizeHostPath("/home/u/e2e.ini"), "/home/u/e2e.ini");
});

test("the views of the ZIP under test are mirrored by name only", async () =>
{
    const {mirrorViewNames, viewEntryNames} = await import("./zip-view-names.mjs");
    const {mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync} = await import("node:fs");
    const {tmpdir} = await import("node:os");
    const {join} = await import("node:path");
    const dir = mkdtempSync(join(tmpdir(), "panopticon-zipviews-"));

    try
    {
        // Minimal ZIP with stored (empty) entries, built by hand: local headers are not needed by the reader.
        const names = ["src/View/Main/Html.php", "src/View/Sites/Html.php", "src/View/Sites/Raw.php",
            "src/View/Trait/ShowOnTrait.php", "src/View/Evil/../../../x.php", "src/Other/Html.php", "vendor/a.php"];
        const records = names.map((name) =>
        {
            const header = Buffer.alloc(46);
            header.writeUInt32LE(0x02014b50, 0);
            header.writeUInt16LE(Buffer.byteLength(name), 28);
            return Buffer.concat([header, Buffer.from(name)]);
        });
        const central = Buffer.concat(records);
        const eocd = Buffer.alloc(22);
        eocd.writeUInt32LE(0x06054b50, 0);
        eocd.writeUInt16LE(names.length, 8);
        eocd.writeUInt16LE(names.length, 10);
        eocd.writeUInt32LE(central.length, 12);
        eocd.writeUInt32LE(0, 16);
        writeFileSync(join(dir, "t.zip"), Buffer.concat([central, eocd]));

        assert.deepEqual(viewEntryNames(join(dir, "t.zip")), [
            "src/View/Main/Html.php", "src/View/Sites/Html.php", "src/View/Sites/Raw.php", "src/View/Trait/ShowOnTrait.php",
        ]);
        assert.equal(mirrorViewNames(join(dir, "t.zip"), join(dir, "out")), 4);
        assert.deepEqual(readdirSync(join(dir, "out")).sort(), ["Main", "Sites", "Trait"]);
        assert.equal(readFileSync(join(dir, "out", "Main", "Html.php"), "utf8"), "");
        writeFileSync(join(dir, "bad.zip"), "not a zip");
        assert.throws(() => viewEntryNames(join(dir, "bad.zip")));
    }
    finally
    {
        rmSync(dir, {recursive: true, force: true});
    }
});
