#!/usr/bin/env bash

set -euo pipefail

: "${GH_TOKEN:?GH_TOKEN is required}"
: "${GITHUB_OUTPUT:?GITHUB_OUTPUT is required}"
: "${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is required}"
: "${RELEASE_ID:?RELEASE_ID is required}"
: "${RELEASE_TAG:?RELEASE_TAG is required}"
: "${RUNNER_TEMP:?RUNNER_TEMP is required}"
: "${SOURCE_COMMIT:?SOURCE_COMMIT is required}"

test "$(git rev-parse HEAD)" = "$SOURCE_COMMIT"
test "$(git status --porcelain)" = ""

output_dir="$RUNNER_TEMP/adult-core-1.0.0-beta.1"
release_json="$RUNNER_TEMP/adult-core-1.0.0-beta.1-release.json"
expected_assets="$RUNNER_TEMP/adult-core-1.0.0-beta.1-assets.tsv"
mkdir -p "$output_dir"

cat > "$expected_assets" <<'ASSETS'
823642210	adult-core-1.0.0-beta.1-INSTALL.md	2405
823642208	adult-core-1.0.0-beta.1-RELEASE-NOTES.md	2664
823642209	adult-core-1.0.0-beta.1-SHA256SUMS.txt	1581
823642206	adult-core-1.0.0-beta.1-STAGING-PUBLIC-KEY.pem	800
823642250	adult-core-1.0.0-beta.1-upgrade.manifest.json	42794
823642249	adult-core-1.0.0-beta.1-upgrade.manifest.sig	685
823642197	adult-core-1.0.0-beta.1-UPGRADE.md	2938
823642252	adult-core-1.0.0-beta.1-upgrade.zip	2617451
823642255	adult-core-1.0.0-beta.1-upgrade.zip.sha256	102
823642251	adult-core-1.0.0-beta.1.manifest.json	86374
823642278	adult-core-1.0.0-beta.1.manifest.sig	685
823642281	adult-core-1.0.0-beta.1.release-matrix.json	13846
823642283	adult-core-1.0.0-beta.1.release-set.json	5796
823642298	adult-core-1.0.0-beta.1.release-set.sig	685
823642314	adult-core-1.0.0-beta.1.zip	5952782
823642323	adult-core-1.0.0-beta.1.zip.sha256	94
ASSETS

test "$(wc -l < "$expected_assets")" -eq 16
gh api --method GET "repos/$GITHUB_REPOSITORY/releases/$RELEASE_ID" > "$release_json"

test "$(jq -r '.id' "$release_json")" = "$RELEASE_ID"
test "$(jq -r '.draft' "$release_json")" = "true"
test "$(jq -r '.prerelease' "$release_json")" = "true"
test "$(jq -r '.tag_name' "$release_json")" = "$RELEASE_TAG"
test "$(jq -r '.target_commitish' "$release_json")" = "$SOURCE_COMMIT"
test "$(jq -r '.assets | length' "$release_json")" -eq 16

while IFS=$'\t' read -r asset_id asset_name asset_size; do
  actual="$(
    jq -r --argjson asset_id "$asset_id" \
      '.assets[] | select(.id == $asset_id) | [.id, .name, .size, .state] | @tsv' \
      "$release_json"
  )"
  expected="$(printf '%s\t%s\t%s\tuploaded' "$asset_id" "$asset_name" "$asset_size")"
  test "$actual" = "$expected"

  gh api \
    --method GET \
    -H 'Accept: application/octet-stream' \
    "repos/$GITHUB_REPOSITORY/releases/assets/$asset_id" \
    > "$output_dir/$asset_name"
  test "$(stat -c '%s' "$output_dir/$asset_name")" = "$asset_size"
done < "$expected_assets"

test "$(find "$output_dir" -maxdepth 1 -type f | wc -l)" -eq 16

(
  cd "$output_dir"
  sha256sum --check adult-core-1.0.0-beta.1-SHA256SUMS.txt
)

php scripts/verify-signed-release-set.php \
  "$output_dir/adult-core-1.0.0-beta.1.zip" \
  "$output_dir/adult-core-1.0.0-beta.1.zip.sha256" \
  "$output_dir/adult-core-1.0.0-beta.1.manifest.json" \
  "$output_dir/adult-core-1.0.0-beta.1.manifest.sig" \
  "$output_dir/adult-core-1.0.0-beta.1-upgrade.zip" \
  "$output_dir/adult-core-1.0.0-beta.1-upgrade.zip.sha256" \
  "$output_dir/adult-core-1.0.0-beta.1-upgrade.manifest.json" \
  "$output_dir/adult-core-1.0.0-beta.1-upgrade.manifest.sig" \
  "$output_dir/adult-core-1.0.0-beta.1.release-matrix.json" \
  "$output_dir/adult-core-1.0.0-beta.1-STAGING-PUBLIC-KEY.pem" \
  "$output_dir/adult-core-1.0.0-beta.1.release-set.json" \
  "$output_dir/adult-core-1.0.0-beta.1.release-set.sig"

echo "output-dir=$output_dir" >> "$GITHUB_OUTPUT"
