#!/usr/bin/env bash
# Local mirror of the CI static job: syntax lint + compatibility gate.
#
# Run from the plugin repository root on any host with PHP on PATH:
#   bash wpqa-local.sh --main-file <path> --slug <slug> --woo <true|false>
#
# The kit is resolved from WPQA_KIT, or a sibling checkout at ../wp-plugin-qa,
# or ~/dev/wp-plugin-qa.
set -euo pipefail

repo_root="$(pwd)"
kit_dir="${WPQA_KIT:-}"
if [ -z "$kit_dir" ] && [ -d ../wp-plugin-qa ]; then kit_dir="$(cd ../wp-plugin-qa && pwd)"; fi
if [ -z "$kit_dir" ] && [ -d "$HOME/dev/wp-plugin-qa" ]; then kit_dir="$HOME/dev/wp-plugin-qa"; fi
if [ -z "$kit_dir" ] || [ ! -f "$kit_dir/bin/wpqa-static-check.php" ]; then
	echo "wp-plugin-qa kit not found. Set WPQA_KIT to a checkout of danielk-am/wp-plugin-qa." >&2
	exit 1
fi

echo "== PHP syntax lint =="
failed=0
while IFS= read -r -d '' file; do
	php -l "$file" || failed=1
done < <(find . -type f -name '*.php' ! -path './.git/*' ! -path './vendor/*' ! -path './node_modules/*' ! -path './build/*' ! -path './pdf-dependencies/*' -print0)
if [ "$failed" -ne 0 ]; then
	echo "FAIL lint"
	exit 1
fi

echo "== Compatibility header and HPOS gate =="
php "$kit_dir/bin/wpqa-static-check.php" "$@"
