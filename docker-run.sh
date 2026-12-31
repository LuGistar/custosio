#!/usr/bin/env bash
docker compose --env-file .env.docker down
#docker compose --env-file .env.docker build --no-cache php
docker compose --env-file .env.docker build php
docker compose --env-file .env.docker up -d