#!/usr/bin/env bash

set -euo pipefail
umask 077

: "${GH_TOKEN:?GH_TOKEN is required}"
: "${GITHUB_OUTPUT:?GITHUB_OUTPUT is required}"
: "${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is required}"
: "${RUNNER_TEMP:?RUNNER_TEMP is required}"

root="$RUNNER_TEMP/adult-core-beta7-beta11-assets"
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

beta7="$root/beta7.tsv"
cat > "$beta7" <<'ASSETS'
833490452	adult-core-1.0.0-beta.7-INSTALL.md	2283	fb7f8cbd188d610420b379d816fb333438554cac3818d7c136818ab584acc528
833490448	adult-core-1.0.0-beta.7-RELEASE-NOTES.md	2020	09651799b9ec2466f9ca650a1680bfe865e5baeba9f822c4ce42305e30e34869
833490453	adult-core-1.0.0-beta.7-SHA256SUMS.txt	1581	eefa891880ded1583b6c1187518f592a03e11aa9ddd422f75b5f264768389ac8
833490455	adult-core-1.0.0-beta.7-STAGING-PUBLIC-KEY.pem	800	8c901773f9d384d4077aaf4a3338b59c43aff1cb539b1f3a32967c5cf87d65db
833490505	adult-core-1.0.0-beta.7-upgrade.manifest.json	48914	4ce249e8895b046c0090a41f4aa9eaa526b058ac23a41ab4e780ed4fdcba1624
833490506	adult-core-1.0.0-beta.7-upgrade.manifest.sig	685	fde647abe1828534ef8e460a0fcf8b2e5979b6f47919a2f26927d03c41555e59
833490449	adult-core-1.0.0-beta.7-UPGRADE.md	1288	bd32a8adfa49496a8faa2a0bdac6fa5ec43605757d78d5b0e5f5d1b05f192883
833490508	adult-core-1.0.0-beta.7-upgrade.zip	2953447	8cc730458fe62e8c756ec0ef2f7da9540416d9530afedb6b6b89d7efe40fe048
833490512	adult-core-1.0.0-beta.7-upgrade.zip.sha256	102	47587767147cf150d72d6e4dce4cf135b73571f9b0ffe8970d354c788505715f
833490526	adult-core-1.0.0-beta.7.manifest.json	75766	0453ce7a8840331454136656e5ef479fe46bdd31e123642825326bd8d40890cb
833490559	adult-core-1.0.0-beta.7.manifest.sig	685	f4d2073ee91f367fadf7269cedbd4cd7649d7638c9447e24739adbc7df04222c
833490563	adult-core-1.0.0-beta.7.release-matrix.json	17038	a8bdcc01837886d5977a5536b4973bb53d0e14e2cd6334ddf08c44af14263263
833490564	adult-core-1.0.0-beta.7.release-set.json	6295	c747a95708af73a67874ad43fd5f6cb4271675ae881289d7c7938aa8c0e96a10
833490566	adult-core-1.0.0-beta.7.release-set.sig	685	6ac36a9bbf3f337b9c0a29c1df306f969a7906e84e9b1d5caac366b8b88ee4e8
833490589	adult-core-1.0.0-beta.7.zip	4547982	9aa613f9d632c55c0f128214872089af615d5cd7ed04b9a193dc76e142a09b0f
833490612	adult-core-1.0.0-beta.7.zip.sha256	94	42eebcc291672d50614e78821ea6edfa68e75609544b6107926f05d54272b38a
ASSETS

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

fetch_release beta.7 469574322 v1.0.0-beta.7-private-staging-fa00b32dbb0d \
  fa00b32dbb0dc1ac1064d265d97622191f39c1d0 "$beta7"
fetch_release beta.11 469747742 v1.0.0-beta.11-private-staging-8a8d4b3e0a23 \
  8a8d4b3e0a231824c90fcc787c160a8a78a65fc2 "$beta11"

cmp "$root/beta.7/adult-core-1.0.0-beta.7-STAGING-PUBLIC-KEY.pem" \
  "$root/beta.11/adult-core-1.0.0-beta.11-STAGING-PUBLIC-KEY.pem"
printf 'asset-root=%s\n' "$root" >> "$GITHUB_OUTPUT"
