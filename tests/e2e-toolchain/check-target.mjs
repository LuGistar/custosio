import assert from "node:assert/strict";
import {readFileSync} from "node:fs";
import {normalizeHostPath} from "./lib/host-path.mjs";

const [project, service, network, id, phpFiles, zip] = process.argv.slice(2);
const [container] = JSON.parse(readFileSync(0, "utf8"));
const {HostConfig: host, Config: config, NetworkSettings, Mounts} = container;
assert.equal(container.Id, id);
assert.equal(config.Labels["com.docker.compose.project"], project);
assert.equal(config.Labels["com.docker.compose.service"], service);
assert.equal(config.Labels["com.docker.compose.oneoff"].toLowerCase(), "false");
assert.deepEqual(Object.keys(NetworkSettings.Networks), [network]);
assert.equal(host.NetworkMode, network);
assert.equal(host.Privileged, false);

for (const key of ["CapAdd", "Devices", "DeviceRequests", "DeviceCgroupRules", "VolumesFrom", "SecurityOpt"])
{
    assert.equal((host[key] ?? []).length, 0, key);
}

for (const key of ["PidMode", "UTSMode", "UsernsMode", "CgroupnsMode"])
{
    assert.ok(["", "private"].includes(host[key] ?? ""), key);
}

assert.ok(["", "private", "shareable"].includes(host.IpcMode));
const sources = new Map([
    ["/usr/local/etc/php/conf.d/zz-e2e.ini", phpFiles + "/e2e.ini"],
    ["/e2e/e2e-prepend.php", phpFiles + "/e2e-prepend.php"],
    ["/e2e/notices-report.php", phpFiles + "/notices-report.php"],
    ["/lab/panopticon.zip", zip],
]);
const normalize = normalizeHostPath;
for (const mount of Mounts)
{
    if (mount.Type === "tmpfs")
    {
        assert.equal(mount.Destination, service === "db" ? "/var/lib/mysql" : "/e2e-log");
    }
    else
    {
        assert.equal(service, "php");
        assert.equal(mount.Type, "bind");
        assert.equal(mount.RW, false);
        assert.equal(mount.Propagation, "rprivate");
        const expected = sources.get(mount.Destination);
        assert.ok(expected);
        assert.equal(normalize(mount.Source), normalize(expected));
    }
}
