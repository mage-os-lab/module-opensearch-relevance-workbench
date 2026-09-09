#!/usr/bin/env bash

set -euo pipefail

if [[ $# -ne 2 ]]; then
    echo "Usage: run-module-lifecycle.sh /path/to/mageos /path/to/php" >&2
    exit 2
fi

script_dir="$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
fixture_root="$(CDPATH= cd -- "$1" && pwd)"
php_binary="$2"
module_name="MageOS_OpenSearchRelevanceWorkbench"
module_disabled=0

restore_module() {
    if [[ "${module_disabled}" -eq 1 ]]; then
        "${fixture_root}/bin/magento" module:enable "${module_name}" --clear-static-content --no-interaction --no-ansi
        "${fixture_root}/bin/magento" setup:upgrade --keep-generated --no-interaction --no-ansi --quiet
        "${fixture_root}/bin/magento" setup:di:compile --no-interaction --no-ansi
        "${fixture_root}/bin/magento" setup:db:status
    fi
}

trap restore_module EXIT

"${php_binary}" "${script_dir}/assert-module-lifecycle.php" "${fixture_root}" capture
"${fixture_root}/bin/magento" module:disable "${module_name}" --clear-static-content --no-interaction --no-ansi
module_disabled=1
"${php_binary}" "${script_dir}/assert-module-lifecycle.php" "${fixture_root}" disabled
restore_module
module_disabled=0
"${php_binary}" "${script_dir}/assert-module-lifecycle.php" "${fixture_root}" restored

trap - EXIT
