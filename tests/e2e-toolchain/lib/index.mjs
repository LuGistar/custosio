import {defineConfig} from "@playwright/test";

export {devices, expect, test} from "@playwright/test";
export {collectPageProblems, PHP_ERROR_PATTERN} from "./page-problems.mjs";

export function defineAkeebaConfig({baseURL, use, ...config})
{
    return defineConfig({
        ...config,
        workers: 1,
        fullyParallel: false,
        retries: 0,
        use: {
            baseURL,
            trace: "retain-on-failure",
            screenshot: "only-on-failure",
            ...use,
        },
    });
}
