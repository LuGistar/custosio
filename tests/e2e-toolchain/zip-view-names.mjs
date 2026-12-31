/**
 * Host-side helper of the browser suite: lists the view directories of src/View INSIDE the tested ZIP and mirrors
 * them as empty placeholder files below <outdir>, so that smoke.spec.mjs counts the views of the ZIP under test
 * (not those of the working copy). Only names are read from the ZIP's central directory; no file content is
 * extracted or executed. Usage: node zip-view-names.mjs <zip> <outdir>
 */
import {closeSync, fstatSync, mkdirSync, openSync, readSync, writeFileSync} from "node:fs";
import {dirname, join} from "node:path";
import {pathToFileURL} from "node:url";

const NAME = /^src\/View\/[A-Za-z0-9_]+\/[A-Za-z0-9_]+\.php$/;

function readAt(fd, position, length)
{
    const buffer = Buffer.alloc(length);
    let done = 0;

    while (done < length)
    {
        const count = readSync(fd, buffer, done, length - done, position + done);

        if (count === 0)
        {
            throw new Error("Unexpected end of ZIP file");
        }

        done += count;
    }

    return buffer;
}

export function viewEntryNames(zipPath)
{
    const fd = openSync(zipPath, "r");

    try
    {
        const size = fstatSync(fd).size;
        const tailLength = Math.min(size, 22 + 0xFFFF);
        const tail = readAt(fd, size - tailLength, tailLength);
        let eocd = -1;

        for (let i = tail.length - 22; i >= 0; i--)
        {
            if (tail.readUInt32LE(i) === 0x06054b50 && i + 22 + tail.readUInt16LE(i + 20) === tail.length)
            {
                eocd = i;
                break;
            }
        }

        if (eocd < 0)
        {
            throw new Error("Not a ZIP file (no end-of-central-directory record)");
        }

        const entries = tail.readUInt16LE(eocd + 10);
        const length = tail.readUInt32LE(eocd + 12);
        const offset = tail.readUInt32LE(eocd + 16);

        if (entries === 0xFFFF || length === 0xFFFFFFFF || offset === 0xFFFFFFFF || length > 64 * 1024 * 1024
            || offset + length > size)
        {
            throw new Error("ZIP64 or oversized central directory is not supported");
        }

        const directory = readAt(fd, offset, length);
        const names = [];
        let position = 0;

        for (let i = 0; i < entries; i++)
        {
            if (position + 46 > directory.length || directory.readUInt32LE(position) !== 0x02014b50)
            {
                throw new Error("Corrupt central directory");
            }

            const nameLength = directory.readUInt16LE(position + 28);
            const extraLength = directory.readUInt16LE(position + 30);
            const commentLength = directory.readUInt16LE(position + 32);
            const name = directory.toString("utf8", position + 46, position + 46 + nameLength);
            position += 46 + nameLength + extraLength + commentLength;

            if (NAME.test(name))
            {
                names.push(name);
            }
        }

        return names;
    }
    finally
    {
        closeSync(fd);
    }
}

export function mirrorViewNames(zipPath, outDir)
{
    const names = viewEntryNames(zipPath);

    if (!names.some((name) => name.endsWith("/Html.php")))
    {
        throw new Error("The ZIP contains no src/View/*/Html.php");
    }

    for (const name of names)
    {
        const target = join(outDir, name.slice("src/View/".length));
        mkdirSync(dirname(target), {recursive: true});
        writeFileSync(target, "");
    }

    return names.length;
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href)
{
    const [zip, out] = process.argv.slice(2);

    if (!zip || !out)
    {
        console.error("Usage: node zip-view-names.mjs <zip> <outdir>");
        process.exit(2);
    }

    try
    {
        console.log(`Mirrored ${mirrorViewNames(zip, out)} view file names from the ZIP.`);
    }
    catch (error)
    {
        console.error(error.message);
        process.exit(1);
    }
}
