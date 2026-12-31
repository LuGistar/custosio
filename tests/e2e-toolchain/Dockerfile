FROM docker.io/library/docker:29.1.4-cli@sha256:06a1ee7af01fecf797268686773f20d1410a8ef4da497144bd08001011b1fffa AS docker-cli
FROM mcr.microsoft.com/playwright:v1.60.0-noble@sha256:9bd26ad900bb5e0f4dee75839e957a89ae89c2b7ab1e76050e559790e946b948 AS playwright

FROM playwright AS proxy
WORKDIR /toolchain
COPY exec-proxy.mjs ./
COPY lib/exec-policy.mjs ./lib/
ENTRYPOINT ["node", "/toolchain/exec-proxy.mjs"]

FROM playwright AS runner
COPY --from=docker-cli /usr/local/bin/docker /usr/local/bin/docker
COPY --from=docker-cli /usr/local/libexec/docker/cli-plugins/docker-compose /usr/local/libexec/docker/cli-plugins/
WORKDIR /toolchain
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund && docker --version && docker compose version
COPY lib/index.mjs lib/page-problems.mjs ./lib/
