set -eu
source "$1"
e2e_local_engine() { return 0; }
unset DOCKER_CONTEXT DOCKER_HOST
# Simulate Windows/Docker Desktop: docker.exe needs drive-letter paths and the active builder is "desktop-linux".
cygpath() { printf "C:/mock%s\n" "$2"; }
docker() {
    case "$1 $2" in
        "context show") echo desktop-linux; return ;;
        "buildx inspect") [[ "$3" == desktop-linux ]] && printf 'Name: desktop-linux\nDriver: docker\n'; return ;;
    esac
    [[ "$1 $2 $4 $6" == "build --builder --target --iidfile" ]]
    [[ "$3" == desktop-linux ]]
    [[ "$7" == C:/mock/* ]]
    local digest=1
    [[ "$5" == runner ]] || digest=2
    printf "sha256:%064d\n" "$digest" > "${7#C:/mock}"
}
e2e_prepare_images mock /mock
[[ "$E2E_RUNNER_IMAGE_ID" == "$(printf "sha256:%064d" 1)" ]]
[[ "$E2E_PROXY_IMAGE_ID" == "$(printf "sha256:%064d" 2)" ]]
# A builder that does not use the docker driver is refused.
docker() { case "$1 $2" in "context show") echo desktop-linux ;; "buildx inspect") echo "Driver: docker-container" ;; esac; }
if e2e_prepare_images mock /mock 2>/dev/null; then echo "non-docker builder driver accepted" >&2; exit 1; fi
# The proxy container has a fixed name and the EXIT trap removes it by that name.
grep -q -- '--detach --name "\$proxy_name"' "$1"
grep -q 'docker rm -f "\$proxy_name"' "$1"
