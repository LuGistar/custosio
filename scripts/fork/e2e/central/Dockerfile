# Central server image of the end-to-end lab: the fork dev image plus libfaketime (controlled clock for task:run).
FROM panopticon-fork-dev:local
RUN apt-get update && apt-get install -y --no-install-recommends libfaketime && rm -rf /var/lib/apt/lists/*
