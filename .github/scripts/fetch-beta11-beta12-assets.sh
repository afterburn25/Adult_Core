#!/usr/bin/env bash

set -euo pipefail
umask 077

: "${GH_TOKEN:?GH_TOKEN is required}"
: "${GITHUB_OUTPUT:?GITHUB_OUTPUT is required}"
: "${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is required}"
: "${RUNNER_TEMP:?RUNNER_TEMP is required}"

root="$RUNNER_TEMP/adult-core-beta11-beta12-assets"
mkdir -p "$root"
chmod 700 "$root"

fetch_release() {
  local version="$1" release_id="$2" tag="$3" commit="$4" table="$5"
  local output="$root/$version" metadata="$root/$version-release.json"
  mkdir -p "$output"
  chmod 700 "$output"
  gh api --method GET "repos/$GITHUB_REPOSITORY/releases/$release_id" > "$metadata"
  test "$(jq -r '.id' "$metadata")" = "$release_id"
  test "$(jq -r '.draft' "$metadata")" = true
  test "$(jq -r '.prerelease' "$metadata")" = true
  test "$(jq -r '.tag_name' "$metadata")" = "$tag"
  test "$(jq -r '.target_commitish' "$metadata")" = "$commit"
  test "$(jq -r '.assets | length' "$metadata")" -eq 16

  while IFS=$'\t' read -r id name size digest; do
    local actual expected
    actual="$(jq -r --argjson id "$id" '.assets[] | select(.id == $id) | [.id,.name,.size,.state,.digest] | @tsv' "$metadata")"
    expected="$(printf '%s\t%s\t%s\tuploaded\tsha256:%s' "$id" "$name" "$size" "$digest")"
    test "$actual" = "$expected"
    gh api --method GET -H 'Accept: application/octet-stream' \
      "repos/$GITHUB_REPOSITORY/releases/assets/$id" > "$output/$name"
    test "$(stat -c '%s' "$output/$name")" = "$size"
    test "$(sha256sum "$output/$name" | cut -d' ' -f1)" = "$digest"
  done < "$table"
  test "$(find "$output" -maxdepth 1 -type f | wc -l)" -eq 16
  (cd "$output" && sha256sum --check "adult-core-1.0.0-$version-SHA256SUMS.txt")
}

beta11="$root/beta11.tsv"
cat > "$beta11" <<'ASSETS'
834077874	adult-core-1.0.0-beta.11-INSTALL.md	2829	c7da061166f5fd9bd3f092b8a9318ec8b4759dae0f2f230298303b43f4bdbd0a
834077871	adult-core-1.0.0-beta.11-RELEASE-NOTES.md	2813	3a199f96e440afe9336ac9a02d3057317415b96ce69208024e421812d45ebca9
834077869	adult-core-1.0.0-beta.11-SHA256SUMS.txt	1596	57ecf05332979e32e5033966177767de19d11b7b3588c697375404b0f4cd6dde
834077866	adult-core-1.0.0-beta.11-STAGING-PUBLIC-KEY.pem	800	8c901773f9d384d4077aaf4a3338b59c43aff1cb539b1f3a32967c5cf87d65db
834077907	adult-core-1.0.0-beta.11-upgrade.manifest.json	51106	7014e953f822344a679de4e184f49f9fc9c3c54088e91a9fcd2f9e00544b974f
834077910	adult-core-1.0.0-beta.11-upgrade.manifest.sig	685	f46a624b5a5551f4ac5bc42cd62e8f7b4aa2b47a8f5ffba62655635922933106
834077864	adult-core-1.0.0-beta.11-UPGRADE.md	1831	88f9291c16ed68c0f645ec328a7f891e97b507678f87e3ddd099b20f44e7c591
834077911	adult-core-1.0.0-beta.11-upgrade.zip	3042689	1743af7e3d54126bd98b129e67b4aaa28744e64c1c6f74a73351f5117f07cc65
834077918	adult-core-1.0.0-beta.11-upgrade.zip.sha256	103	26203c5a64b443406d1dd4f472b412bc470b92bd983d76c4f67965cd296d0500
834077915	adult-core-1.0.0-beta.11.manifest.json	80875	32b6182b8a26eb856dc2710e07dea9720545a0e233cb26a689f55b9f61a60112
834077944	adult-core-1.0.0-beta.11.manifest.sig	685	bd569e34377d1a15d129f3e9564ff9398c29a856351a4de5c37dd6d0ff5852f5
834077947	adult-core-1.0.0-beta.11.release-matrix.json	17038	a8bdcc01837886d5977a5536b4973bb53d0e14e2cd6334ddf08c44af14263263
834077952	adult-core-1.0.0-beta.11.release-set.json	6794	47bbad9eecea6ba6daefe52505b059dd6c2ec59db5d6cefae91140ba4ec8b1e5
834077956	adult-core-1.0.0-beta.11.release-set.sig	685	46ad609c2be311b82a0dff0007ace6c24ddd40884ce6f91c9382fbfb5046d694
834077955	adult-core-1.0.0-beta.11.zip	4692349	8d3197068e189cafca12ba45fb5af81f8ab2308a12a64b434d35191707b8d5a7
834077975	adult-core-1.0.0-beta.11.zip.sha256	95	68ecb9744a46ef8bc6572172e3cc99082a791c6f8292a64fa5d8d09fa9fe63c8
ASSETS

beta12="$root/beta12.tsv"
cat > "$beta12" <<'ASSETS'
839885700	adult-core-1.0.0-beta.12-INSTALL.md	3024	fee99285c112a574de6d484133f12c61b7af379a92af46e11250cb9e42c5c274
839885711	adult-core-1.0.0-beta.12-RELEASE-NOTES.md	3292	f51778ca3f2c5e86f9dc1c1c159d1f37adb3590ebfa93d1123a7b5687aacf4ef
839885704	adult-core-1.0.0-beta.12-SHA256SUMS.txt	1596	807e4fd558370da5be2964410a0a2373263808944936d28dc041dbf4c4816fe9
839885716	adult-core-1.0.0-beta.12-STAGING-PUBLIC-KEY.pem	800	8c901773f9d384d4077aaf4a3338b59c43aff1cb539b1f3a32967c5cf87d65db
839885744	adult-core-1.0.0-beta.12-upgrade.manifest.json	58917	d2c1badba8d9d5fe8515c371b58f014863c4a3d391fdecf36c07f342aca99445
839885752	adult-core-1.0.0-beta.12-upgrade.manifest.sig	685	d38e47d474a47612ca7190fe466d28ef84d69dd7cc556b3eedf4e0a288f17552
839885701	adult-core-1.0.0-beta.12-UPGRADE.md	2382	07ae023ebdaa736b8408d586ee2cdecbe807d89a70c7ad046ee8fc540f88f4d7
839885745	adult-core-1.0.0-beta.12-upgrade.zip	3787430	c78d081ca1e4858cde842442852927a8fa8129579e574b42bea311e11ca17b70
839885746	adult-core-1.0.0-beta.12-upgrade.zip.sha256	103	889b14e0ad89ee1e7e131933ba366aa3325a6324817cad15e04313140ebd1e91
839885755	adult-core-1.0.0-beta.12.manifest.json	101779	050898546e1d171b85ff9d5e680eb5198cf5f2028f7646bd79ae194c2fc37ebc
839885777	adult-core-1.0.0-beta.12.manifest.sig	685	c080681f9844ca961ca76b66f0f56b50c6f38cec88bce375bcb6c17c94b25b3b
839885783	adult-core-1.0.0-beta.12.release-matrix.json	17329	512a336bf826470a8bb16bc379ee3de7a74c6f6a1e0c19ce8ae3e38d13587180
839885788	adult-core-1.0.0-beta.12.release-set.json	6794	dc9a4d030c8f5372327c0df0a5710bebf1c17c536f5241d725b0fa8325350286
839885790	adult-core-1.0.0-beta.12.release-set.sig	685	d0ac1be3e68b8790c0ba0bc9c2f0ff70a701fdc06b243d46d08c065fc1e7ac7f
839885791	adult-core-1.0.0-beta.12.zip	34604849	a6999d14fcfa774b05a25140d8d2f55955008f8cf53bd09f1a742a46e1f5de37
839885816	adult-core-1.0.0-beta.12.zip.sha256	95	b4c9e113c4474a362fafbcb3ff743c8e09c96a83be12b851a969661f85b42d91
ASSETS

fetch_release beta.11 469747742 v1.0.0-beta.11-private-staging-8a8d4b3e0a23 \
  8a8d4b3e0a231824c90fcc787c160a8a78a65fc2 "$beta11"
fetch_release beta.12 470975868 v1.0.0-beta.12-private-staging-53bd8e247f6d \
  53bd8e247f6dbb6efc241de3f95fd4a580b1fe0b "$beta12"

cmp "$root/beta.11/adult-core-1.0.0-beta.11-STAGING-PUBLIC-KEY.pem" \
  "$root/beta.12/adult-core-1.0.0-beta.12-STAGING-PUBLIC-KEY.pem"
printf 'asset-root=%s\n' "$root" >> "$GITHUB_OUTPUT"
