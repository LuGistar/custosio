export const PHP_ERROR_PATTERN =
    /\b(?:Fatal error|Parse error|Recoverable fatal error)\s*(?:<\/\w+>\s*)*:/i;

export function collectPageProblems(page)
{
    const problems = [];
    page.on("pageerror", (error) => problems.push(`pageerror: ${error.message}`));
    page.on("console", (message) =>
    {
        if (message.type() === "error")
        {
            problems.push(`console.error: ${message.text()}`);
        }
    });
    page.on("requestfailed", (request) =>
    {
        problems.push(`${request.failure()?.errorText ?? "Request failed"}: ${request.url()}`);
    });
    page.on("response", (response) =>
    {
        if (response.status() >= 400 && response.request().resourceType() !== "document")
        {
            problems.push(`HTTP ${response.status()}: ${response.url()}`);
        }
    });

    return {take: () => problems.splice(0)};
}
