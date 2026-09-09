#!/usr/bin/env bash

set -euo pipefail

if [[ $# -gt 1 ]]; then
    echo "Usage: assert-llm-runtime-image.sh [image-tag]" >&2
    exit 2
fi

image_tag="${1:-osrw-mageos-llm-runtime-candidate:3.8.0.0}"
expected_image_id="sha256:f07870c3cdd004c542249921f7c092b8c092f5f42549a7faf9190b5ea14b3781"
expected_jar_hash="d3ef575e3e4979678dc01bf1dcce51021493b4d11fb7f1be8ad982877c16a1c0"
expected_license_hash="869975aef7b55c1b9dc0b0d65f8c3bf4e6c637b60bc5dd918b48893886d28da1"
jar_path="/usr/share/opensearch/plugins/opensearch-search-relevance/slf4j-api-1.7.36.jar"
license_path="/usr/share/opensearch/plugins/opensearch-search-relevance/SLF4J-LICENSE.txt"

actual_image_id="$(docker image inspect "${image_tag}" --format '{{.Id}}')"

if [[ "${actual_image_id}" != "${expected_image_id}" ]]; then
    echo "Reviewed runtime image mismatch: expected ${expected_image_id}, got ${actual_image_id}" >&2
    exit 1
fi

hash_output="$(
    docker run --rm --entrypoint sha256sum "${image_tag}" "${jar_path}" "${license_path}"
)"
actual_jar_hash="$(printf '%s\n' "${hash_output}" | awk 'NR == 1 {print $1}')"
actual_license_hash="$(printf '%s\n' "${hash_output}" | awk 'NR == 2 {print $1}')"

if [[ "${actual_jar_hash}" != "${expected_jar_hash}" ]]; then
    echo "Reviewed runtime JAR mismatch: expected ${expected_jar_hash}, got ${actual_jar_hash}" >&2
    exit 1
fi

if [[ "${actual_license_hash}" != "${expected_license_hash}" ]]; then
    echo "Reviewed runtime license mismatch: expected ${expected_license_hash}, got ${actual_license_hash}" >&2
    exit 1
fi

printf '{\n'
printf '    "reviewed_runtime_image": "PASS",\n'
printf '    "image_id": "%s",\n' "${actual_image_id}"
printf '    "jar_sha256": "%s",\n' "${actual_jar_hash}"
printf '    "license_sha256": "%s"\n' "${actual_license_hash}"
printf '}\n'
