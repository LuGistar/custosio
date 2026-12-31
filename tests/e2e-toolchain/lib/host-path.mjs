/**
 * Normalizes a bind-mount source for comparison. Docker Desktop reports Windows paths as /run/desktop/mnt/host/s/...
 * (or s:\...), the launcher passes S:/.... Windows paths are case-insensitive, so a path that starts with a drive
 * letter is compared in lower case; POSIX paths stay case-sensitive.
 */
export function normalizeHostPath(path)
{
    const normalized = path.replaceAll("\\", "/").replace(/^\/run\/desktop\/mnt\/host\/([A-Za-z])(?=\/|$)/, "$1:");

    return /^[A-Za-z]:(\/|$)/.test(normalized) ? normalized.toLowerCase() : normalized;
}
