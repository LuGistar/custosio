#!/usr/bin/env bash
# Source this file from the host-side suite launchers.

e2e_local_engine()
{
    local endpoint
    if [[ -n "${DOCKER_CONTEXT:-}" || -z "${DOCKER_HOST:-}" ]]; then
        endpoint="$(docker context inspect "${DOCKER_CONTEXT:-$(docker context show)}" --format '{{.Endpoints.docker.Host}}')" ||
            return
    else
        endpoint="$DOCKER_HOST"
    fi
    # DOCKER_BUILDKIT=1 is Docker's own default and harmless; any other builder selection is not.
    if [[ -n "${BUILDX_BUILDER:-}${BUILDKIT_HOST:-}" || -n "${DOCKER_BUILDKIT:-}" && "${DOCKER_BUILDKIT:-}" != 1 ]]; then
        echo "E2E requires Docker's default local builder." >&2
        return 1
    fi
    case "$endpoint" in
        unix:///var/run/docker.sock|npipe:////./pipe/docker_engine|npipe:////./pipe/dockerDesktopLinuxEngine) ;;
        *) echo "E2E requires a local Docker Engine with its standard local socket." >&2; return 1 ;;
    esac
}

# Name of the builder that belongs to the (already validated) local engine endpoint. Docker Desktop
# builds through the "desktop-linux" builder, plain Linux through "default"; both use the docker driver.
e2e_builder()
{
    local name
    if [[ -n "${DOCKER_CONTEXT:-}" || -z "${DOCKER_HOST:-}" ]]; then
        name="${DOCKER_CONTEXT:-$(docker context show)}" || return
    else
        name=default
    fi
    [[ "$name" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]*$ ]] || return 1
    docker buildx inspect "$name" 2>/dev/null | grep -qE '^Driver:[[:space:]]+docker$' || {
        echo "E2E requires a builder with the docker driver." >&2
        return 1
    }
    printf '%s\n' "$name"
}

e2e_prepare_images()
{
    local project="$1" repo="$2"
    e2e_local_engine || return
    [[ "$project" =~ ^[a-z0-9][a-z0-9_-]*$ ]] || return 1
    local iid_dir runner_iid proxy_iid docker_dir builder result=0
    builder="$(e2e_builder)" || return
    E2E_RUNNER_IMAGE_ID=""
    E2E_PROXY_IMAGE_ID=""
    iid_dir="$(mktemp -d)" || return
    # docker.exe cannot resolve MSYS paths such as /tmp/tmp.X.
    docker_dir="$iid_dir"
    if command -v cygpath >/dev/null 2>&1; then docker_dir="$(cygpath -m "$iid_dir")"; fi
    runner_iid="$iid_dir/runner.iid"
    proxy_iid="$iid_dir/proxy.iid"

    docker build --builder "$builder" --target runner --iidfile "$docker_dir/runner.iid" "$repo/tests/e2e-toolchain" &&
        docker build --builder "$builder" --target proxy --iidfile "$docker_dir/proxy.iid" "$repo/tests/e2e-toolchain" ||
        result=$?
    if [[ "$result" -eq 0 && -f "$runner_iid" && -f "$proxy_iid" ]]; then
        E2E_RUNNER_IMAGE_ID="$(< "$runner_iid")"
        E2E_PROXY_IMAGE_ID="$(< "$proxy_iid")"
        if [[ ! "$E2E_RUNNER_IMAGE_ID" =~ ^sha256:[0-9a-f]{64}$ || ! "$E2E_PROXY_IMAGE_ID" =~ ^sha256:[0-9a-f]{64}$ ]]; then
            echo "Docker build returned an invalid E2E image ID." >&2
            result=1
        fi
    fi

    if [[ -z "$E2E_RUNNER_IMAGE_ID" || -z "$E2E_PROXY_IMAGE_ID" ]]; then
        result=1
    fi
    rm -f -- "$runner_iid" "$proxy_iid"
    rmdir -- "$iid_dir"
    return "$result"
}

e2e_playwright()
(
    local project="$1" compose_file="$2" repo="$3" suite="$4" out="$5" services="$6"
    shift 6
    [[ "${1:-}" == "--" ]] || return 1
    shift
    e2e_local_engine || return
    [[ "$project" =~ ^[a-z0-9][a-z0-9_-]*$ ]] || return 1

    local app_network="${project}_default" socket_volume="" proxy_name="" proxy_id="" ids="" service id target runner_image proxy_image
    local network_info expected_services compose_prefix network_members views_dir=""
    set -o pipefail
    runner_image="${E2E_RUNNER_IMAGE_ID:-}"
    proxy_image="${E2E_PROXY_IMAGE_ID:-}"
    [[ "$runner_image" =~ ^sha256:[0-9a-f]{64}$ && "$proxy_image" =~ ^sha256:[0-9a-f]{64}$ ]] || return 1
    local lab_zip=""
    if [[ "$suite" == tests/Installation/browser ]]; then
        lab_zip="${INSTALLTEST_ZIP:?Expected host ZIP path}"
    else
        lab_zip="${BROWSERTEST_ZIP:?Expected host ZIP path}"
    fi
    local -a runner_env permitted_vars targets members
    network_info="$(docker network inspect --format '{{.Internal}} {{index .Labels "com.docker.compose.project"}}' "$app_network")" ||
        return
    if [[ "$network_info" != "true $project" ]]; then
        echo "Expected the internal default network of Compose project $project." >&2
        return 1
    fi

    case "$suite:$services" in
        tests/browser:php,db)
            compose_prefix=BROWSERTEST
            expected_services="php db"
            permitted_vars=(BROWSERTEST_PHP BROWSERTEST_DB_IMAGE BROWSERTEST_DB_PLATFORM
                BROWSERTEST_ADMIN_USER BROWSERTEST_ADMIN_PASSWORD)
            ;;
        tests/Installation/browser:php)
            compose_prefix=INSTALLTEST
            expected_services="php db"
            permitted_vars=(INSTALLTEST_PHP INSTALLTEST_DB_IMAGE INSTALLTEST_DB_PLATFORM
                INSTALLTEST_LANGS INSTALLTEST_PATHS INSTALLTEST_COMBO
                )
            ;;
        *) return 1 ;;
    esac

    # Scope the daemon to the exact containers created by this Compose project.
    IFS=, read -r -a targets <<< "$services"
    for service in $expected_services; do
        id="$(docker compose -f "$compose_file" -p "$project" ps --status running -q "$service")" || return
        [[ "$id" =~ ^[0-9a-f]{64}$ ]] || return 1
        docker inspect "$id" |
            node "$repo/tests/e2e-toolchain/check-target.mjs" "$project" "$service" "$app_network" "$id" \
                "${compose_file%/*}" "$lab_zip" || return

        members+=("$id")
        for target in "${targets[@]}"; do
            if [[ "$service" == "$target" ]]; then
                ids="${ids:+$ids,}$id"
            fi
        done
    done

    network_info="$(docker network inspect --format '{{range $id, $_ := .Containers}}{{$id}} {{end}}' "$app_network")" ||
        return
    [[ " $network_info" == *" ${members[0]} "* && " $network_info" == *" ${members[1]} "* ]] || return 1
    read -r -a network_members <<< "$network_info"
    [[ "${#network_members[@]}" -eq "${#members[@]}" ]] || return 1

    mkdir -p "$out" || return
    out="$out/playwright"
    mkdir "$out" || return

    # The views of the ZIP under test (names only, see zip-view-names.mjs): smoke.spec.mjs counts them.
    views_dir="$(mktemp -d)" || return
    if command -v cygpath >/dev/null 2>&1; then views_dir="$(cygpath -m "$views_dir")"; fi
    node "$repo/tests/e2e-toolchain/zip-view-names.mjs" "$lab_zip" "$views_dir" || { rm -rf -- "$views_dir"; return 1; }

    # Removed by its fixed name, so it is cleaned up even if "docker run --detach" fails after creating it.
    trap '[[ -z "$proxy_name" ]] || docker rm -f "$proxy_name" >/dev/null 2>&1
          [[ -z "$socket_volume" ]] || docker volume rm "$socket_volume" >/dev/null
          rm -rf -- "$views_dir"' EXIT
    socket_volume="$project-e2e-rpc-$(node -p 'require("node:crypto").randomUUID()')" || return
    docker volume create "$socket_volume" >/dev/null || return
    proxy_name="$project-e2e-proxy-${socket_volume##*-}"
    proxy_id="$(MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL="*" docker run --pull never --detach --name "$proxy_name" --network none \
        --read-only --cap-drop ALL --security-opt=no-new-privileges \
        --mount type=bind,source=/var/run/docker.sock,target=/var/run/docker.sock,readonly \
        --mount "type=volume,source=$socket_volume,target=/rpc" \
        --env "LAB_CONTAINER_IDS=$ids" "$proxy_image")" || return

    local variable
    for variable in "${permitted_vars[@]}"; do
        if [[ -v "$variable" ]]; then
            runner_env+=(--env "$variable=${!variable}")
        fi
    done
    if [[ "$compose_prefix" == INSTALLTEST ]]; then
        runner_env+=(--env INSTALLTEST_ZIP=/dev/null)
    else
        runner_env+=(--env BROWSERTEST_ZIP=/dev/null)
    fi

    # Copy only declarative test inputs into the runner. Its writable tree holds
    # authentication state and Compose has no access to the host repository.
    local fixture_mount="/source/lib" fixture_source="$repo/$suite/lib"
    if [[ "$compose_prefix" == BROWSERTEST ]]; then
        fixture_mount=/source/fixtures.mjs
        fixture_source="$repo/$suite/fixtures.mjs"
    fi
    MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL="*" docker run --pull never --rm --init --network "$app_network" \
        --cap-drop ALL --security-opt=no-new-privileges --shm-size=1g \
        --mount "type=bind,source=$repo/$suite/specs,target=/source/specs,readonly" \
        --mount "type=bind,source=$repo/$suite/playwright.config.mjs,target=/source/playwright.config.mjs,readonly" \
        --mount "type=bind,source=$fixture_source,target=$fixture_mount,readonly" \
        --mount "type=bind,source=$views_dir,target=/workspace/src/View,readonly" \
        --mount "type=bind,source=$compose_file,target=/source/compose.yml,readonly" \
        --mount "type=bind,source=$out,target=/results" \
        --mount "type=volume,source=$socket_volume,target=/rpc,readonly" --env DOCKER_HOST=unix:///rpc/docker.sock \
        --env "${compose_prefix}_BASE_URL=http://php" \
        --env "${compose_prefix}_PROJECT=$project" \
        --env "${compose_prefix}_COMPOSE_FILE=/workspace/$suite/docker/compose.yml" \
        --env "${compose_prefix}_RESULTS_DIR=/results" \
        "${runner_env[@]}" "$runner_image" bash -ec '
            suite="$1"
            shift
            mkdir -p "/workspace/$suite/docker"
            ln -s /toolchain /workspace/tests/e2e-toolchain
            cd "/workspace/$suite"
            cp -R /source/specs /source/playwright.config.mjs .
            cp /source/compose.yml docker/compose.yml
            if [[ -d /source/lib ]]; then
                cp -R /source/lib .
            else
                cp /source/fixtures.mjs .
            fi
            for ((attempt=0; attempt<30; attempt++)); do
                if docker version >/dev/null 2>&1; then
                    for arg in "$@"; do
                        if [[ "$arg" == "--headed" ]]; then
                            exec xvfb-run -a node /toolchain/node_modules/@playwright/test/cli.js test "$@"
                        fi
                    done
                    exec node /toolchain/node_modules/@playwright/test/cli.js test "$@"
                fi
                sleep 1
            done
            echo "Exec proxy did not answer Docker negotiation." >&2
            exit 1
        ' runner "$suite" "$@"
)
