#!/usr/bin/env bash

set -euo pipefail

if [[ $# -gt 1 ]]; then
    echo "Usage: preview-llm-runtime-retirement.sh [image-tag]" >&2
    exit 2
fi

script_dir="$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
image_tag="${1:-osrw-mageos-llm-runtime-candidate:3.8.0.0}"
expected_image_id="sha256:f07870c3cdd004c542249921f7c092b8c092f5f42549a7faf9190b5ea14b3781"
retirement_owner="${OSRW_RUNTIME_RETIREMENT_OWNER:-}"
php_binary="$(command -v php)"
dependent_containers=()

"${script_dir}/assert-llm-runtime-image.sh" "${image_tag}" >/dev/null
actual_image_id="$(docker image inspect "${image_tag}" --format '{{.Id}}')"

if [[ "${actual_image_id}" != "${expected_image_id}" ]]; then
    echo "Retirement preflight image identity changed after verification." >&2
    exit 1
fi

while IFS= read -r container_row; do
    if [[ -n "${container_row}" ]]; then
        dependent_containers+=("${container_row}")
    fi
done < <(
    docker ps -a \
        --no-trunc \
        --filter "ancestor=${actual_image_id}" \
        --format '{{.ID}}|{{.Names}}|{{.Status}}'
)

if [[ ${#dependent_containers[@]} -gt 0 ]]; then
    preflight_status="BLOCKED_DEPENDENT_CONTAINERS"
    exit_code=1
elif [[ -z "${retirement_owner//[[:space:]]/}" ]]; then
    preflight_status="BLOCKED_OWNER_OPEN"
    retirement_owner="OPEN"
    exit_code=1
else
    preflight_status="LOCAL_PRECHECK_PASS"
    exit_code=0
fi

json_string() {
    "${php_binary}" -r '
        echo json_encode(
            $argv[1],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    ' "$1"
}

printf '{\n'
printf '    "runtime_retirement_preflight": "%s",\n' "${preflight_status}"
printf '    "image_tag": %s,\n' "$(json_string "${image_tag}")"
printf '    "image_id": "%s",\n' "${actual_image_id}"
printf '    "operational_owner": %s,\n' "$(json_string "${retirement_owner}")"
printf '    "dependent_container_count": %d,\n' "${#dependent_containers[@]}"
printf '    "dependent_containers": ['

for index in "${!dependent_containers[@]}"; do
    IFS='|' read -r container_id container_name container_status <<< "${dependent_containers[${index}]}"

    if [[ "${index}" -gt 0 ]]; then
        printf ','
    fi

    printf '\n        {'
    printf '"id": %s, ' "$(json_string "${container_id}")"
    printf '"name": %s, ' "$(json_string "${container_name}")"
    printf '"status": %s' "$(json_string "${container_status}")"
    printf '}'
done

if [[ ${#dependent_containers[@]} -gt 0 ]]; then
    printf '\n    '
fi

printf '],\n'
printf '    "external_dependency_review_required": true,\n'
printf '    "requires_separate_approval": true,\n'
printf '    "candidate_image_removal": false,\n'
printf '    "remote_resource_deletion": false\n'
printf '}\n'

exit "${exit_code}"
