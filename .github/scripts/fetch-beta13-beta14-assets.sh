#!/usr/bin/env bash

set -euo pipefail
umask 077
test "$GITHUB_REPOSITORY" = afterburn25/Adult_Core

: "${GH_TOKEN:?GH_TOKEN is required}"
: "${GITHUB_OUTPUT:?GITHUB_OUTPUT is required}"
: "${GITHUB_REPOSITORY:?GITHUB_REPOSITORY is required}"
: "${RUNNER_TEMP:?RUNNER_TEMP is required}"

root="$RUNNER_TEMP/adult-core-beta13-beta14-assets"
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

beta13="$root/beta13.tsv"
cat > "$beta13" <<'ASSETS'
841622197	adult-core-1.0.0-beta.13-INSTALL.md	3025	d71bda55c651582a72ea50feadccd46af4206a8e4f4e572a4891902d4b7e1f84
841622215	adult-core-1.0.0-beta.13-RELEASE-NOTES.md	4156	28233ac399d147f91a521896bfc11152191d2b1759d5bf7e2e1294d18acf30a0
841622207	adult-core-1.0.0-beta.13-SHA256SUMS.txt	1596	d6fceb2f7d04fb17510cfa671730db89db3c06168b145008c68c55182bfbaa66
841622205	adult-core-1.0.0-beta.13-STAGING-PUBLIC-KEY.pem	800	8c901773f9d384d4077aaf4a3338b59c43aff1cb539b1f3a32967c5cf87d65db
841622211	adult-core-1.0.0-beta.13-UPGRADE.md	2402	47af9efa6695883b7c01b2ffdc63215387346c28aab9a4f236b2bb09a0646983
841622261	adult-core-1.0.0-beta.13-upgrade.manifest.json	58917	d505bc86553316686237119d91552dfde2fb06f33965350c7ea12647bdb79616
841622264	adult-core-1.0.0-beta.13-upgrade.manifest.sig	685	8d0980aece5f42623b5b96c808637ce408cbb04e306fde46f842eca0c029a3f2
841622265	adult-core-1.0.0-beta.13-upgrade.zip	3818389	8dbad7c9814e310a5350b5a7bb65554cbf04ab5ca1bef2d35e3763faaf407ce8
841622270	adult-core-1.0.0-beta.13-upgrade.zip.sha256	103	a43953453af5e42fd4b5d26a561130fa5e8e0d3e3f650965c594992cd6dc285a
841622274	adult-core-1.0.0-beta.13.manifest.json	107081	0d19c7167783aa3857ff660c6a5f0d1756f7a7e675cf3addd3312fa50ae315d9
841622301	adult-core-1.0.0-beta.13.manifest.sig	685	b1728c60f06452ff9010d2f364fea5dc15cc63889a38f31192de5f59982bf878
841622306	adult-core-1.0.0-beta.13.release-matrix.json	17329	512a336bf826470a8bb16bc379ee3de7a74c6f6a1e0c19ce8ae3e38d13587180
841622313	adult-core-1.0.0-beta.13.release-set.json	6794	bcb64dc405daa1294ee08311a0365cdb8776e8ab96496dc806e806e86099c670
841622317	adult-core-1.0.0-beta.13.release-set.sig	685	3798a8c716cc8f695f2e24575fa4c060f8971bf0bff17f1586d61eb08ab38e83
841622325	adult-core-1.0.0-beta.13.zip	35121454	4f9125748535985ddcb1ed12ee8f63bf1e83a4ed2dad7b2cc68f60a0c2b1598b
841622352	adult-core-1.0.0-beta.13.zip.sha256	95	ee73011993a741c6dc87eec040de7a0b57e23d7b32a6c19a5d132b0700d437f1
ASSETS

beta14="$root/beta14.tsv"
cat > "$beta14" <<'ASSETS'
909517612	adult-core-1.0.0-beta.14-INSTALL.md	3171	80774862700a309224a9bd639ca6fb0d6d526d69ea16f4fd4a4c9a8387825bc9
909517616	adult-core-1.0.0-beta.14-RELEASE-NOTES.md	1963	f79253ee8da47756aeb9733b476c52d47da0625f84cc78b889623794cfcd2b80
909517610	adult-core-1.0.0-beta.14-SHA256SUMS.txt	1596	0d92894c189707ae35c7f08b0bc6c4d6e4969218db24bd0de3861c1f76ca7524
909517609	adult-core-1.0.0-beta.14-STAGING-PUBLIC-KEY.pem	800	8c901773f9d384d4077aaf4a3338b59c43aff1cb539b1f3a32967c5cf87d65db
909517613	adult-core-1.0.0-beta.14-UPGRADE.md	2411	e8f1ca19132fae9cfe6de59d72bcc9291cd3bc519fd051e8edd113b4a129fbe7
909517627	adult-core-1.0.0-beta.14-upgrade.manifest.json	61807	2e719e68738fab71bfe01aa09ee0564f817e4ffee4302cdf6090b08bc7349f46
909517629	adult-core-1.0.0-beta.14-upgrade.manifest.sig	685	2fb944e2c32a73dcda076cec7706f780021db4626ee7f309df8da0e3bfc0c5b5
909517628	adult-core-1.0.0-beta.14-upgrade.zip	4220132	3589be0344a3abe0a851b03423e3205a8b12a22be92367c15159b9c21e6b1329
909517636	adult-core-1.0.0-beta.14-upgrade.zip.sha256	103	06b6828bfdef7583981894d26863aedd823617fa4ac0c96627021813b45186ea
909517638	adult-core-1.0.0-beta.14.manifest.json	112559	ea41d2b87f4d4a1594419f48b3efbc0e386524d798e7d33798e6dbda4dbd87ba
909517671	adult-core-1.0.0-beta.14.manifest.sig	685	5243d291271762382de58215f52d5e9701fee63aa50a8a2442a95836f2be6da6
909517672	adult-core-1.0.0-beta.14.release-matrix.json	17329	512a336bf826470a8bb16bc379ee3de7a74c6f6a1e0c19ce8ae3e38d13587180
909517678	adult-core-1.0.0-beta.14.release-set.json	6794	7118df0f80f72e33969e60615ca59a6659df91c9a8641aee409120f8d174cea2
909517681	adult-core-1.0.0-beta.14.release-set.sig	685	b13381a21bc2a2ba2b9097d0014b2501e6d305cb593a48f8688a5a4573e1cf14
909517704	adult-core-1.0.0-beta.14.zip	36571044	1384c9760ba2be240e13bd48e408a633ebd86d1cd0b4ae5c125d91a34d2c958a
909517719	adult-core-1.0.0-beta.14.zip.sha256	95	d9a8a82dd335675c2303a079721f5ebc931d7f291486d5cf4a1574c7213360a1
ASSETS

fetch_release beta.13 471334417 v1.0.0-beta.13-private-staging-5dafcd183388 \
  5dafcd18338834df111402b6d7475c6cb287b8f3 "$beta13"
fetch_release beta.14 489793948 v1.0.0-beta.14-private-staging-068ea077af65 \
  068ea077af6559dd100a77b2caab25c1582fc1c8 "$beta14"

cmp "$root/beta.13/adult-core-1.0.0-beta.13-STAGING-PUBLIC-KEY.pem" \
  "$root/beta.14/adult-core-1.0.0-beta.14-STAGING-PUBLIC-KEY.pem"
printf 'asset-root=%s\n' "$root" >> "$GITHUB_OUTPUT"
