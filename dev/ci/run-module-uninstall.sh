#!/usr/bin/env bash

set -euo pipefail

if [[ $# -ne 3 ]]; then
    echo "Usage: run-module-uninstall.sh /path/to/mageos /path/to/php http://127.0.0.1:9200" >&2
    exit 2
fi

script_dir="$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
fixture_root="$(CDPATH= cd -- "$1" && pwd)"
php_binary="$2"
opensearch_url="$3"
module_name="MageOS_OpenSearchRelevanceWorkbench"
package_name="mage-os/module-opensearch-relevance-workbench"
fixture_marker="${fixture_root}/var/.osrw-disposable-fixture"

if [[ ! -f "${fixture_marker}" ]]; then
    echo "Refusing module uninstall outside a marked disposable fixture: ${fixture_root}" >&2
    exit 2
fi

if ! "${php_binary}" -r '
    $parts = parse_url($argv[1]);
    $hosts = ["127.0.0.1", "localhost", "::1"];
    exit(
        is_array($parts)
        && ($parts["scheme"] ?? null) === "http"
        && in_array($parts["host"] ?? null, $hosts, true)
        && isset($parts["port"])
        && !isset($parts["user"])
        && !isset($parts["pass"])
        && !isset($parts["query"])
        && !isset($parts["fragment"])
        && (($parts["path"] ?? "") === "")
            ? 0
            : 1
    );
' "${opensearch_url}"; then
    echo "Module uninstall rehearsal requires an unauthenticated loopback OpenSearch URL." >&2
    exit 2
fi

"${php_binary}" "${script_dir}/assert-module-uninstall.php" "${fixture_root}" 'capture' "${opensearch_url}"
printf 'y\n' | "${fixture_root}/bin/magento" module:uninstall \
    "${module_name}" \
    --clear-static-content \
    --no-ansi

if composer --working-dir="${fixture_root}" show "${package_name}" >/dev/null 2>&1; then
    echo "Workbench Composer package remained installed after module:uninstall." >&2
    exit 1
fi

"${fixture_root}/bin/magento" setup:di:compile --no-interaction --no-ansi
"${php_binary}" "${script_dir}/assert-module-uninstall.php" "${fixture_root}" 'uninstalled' "${opensearch_url}"
