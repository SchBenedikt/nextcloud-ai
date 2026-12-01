#!/usr/bin/env bash
# Verify a published EVA release archive (issue #987).
#
#   tools/verify-release.sh eva_ai-1.2.3.tar.gz \
#       --sums SHA256SUMS --version 1.2.3 [--sbom eva_ai-1.2.3.sbom.cdx.json]
#
# Checks, in order:
#   1. the archive exists and its SHA-256 matches the published checksum file;
#   2. the archive is a gzip-compressed tar containing appinfo/info.xml;
#   3. the <version> inside info.xml equals --version (the release tag without
#      the leading "v"), proving the artifact corresponds to its tag;
#   4. when --sbom is given, the SBOM is CycloneDX JSON naming the same version.
#
# Exits non-zero with a message on the first failed check. Requires only
# bash, tar, gzip, sha256sum and sed — everything a release reviewer has.
set -euo pipefail

usage() {
	echo "Usage: $0 <archive.tar.gz> [--sums FILE] [--version X.Y.Z] [--sbom FILE]" >&2
	exit 2
}

archive="${1:-}"
[[ -n "$archive" && -f "$archive" ]] || usage
shift

sums=""
version=""
sbom=""
while [[ $# -gt 0 ]]; do
	case "$1" in
		--sums) sums="${2:?--sums needs a file}"; shift 2 ;;
		--version) version="${2:?--version needs a value}"; shift 2 ;;
		--sbom) sbom="${2:?--sbom needs a file}"; shift 2 ;;
		*) usage ;;
	esac
done

if [[ -n "$sums" ]]; then
	[[ -f "$sums" ]] || { echo "verify-release: checksum file not found: $sums" >&2; exit 1; }
	# sha256sum -c understands both "<hash>  <name>" and "<hash> *<name>".
	# Check only this archive's line so a multi-artifact sums file works.
	line="$(grep -F "$(basename "$archive")" "$sums" || true)"
	[[ -n "$line" ]] || { echo "verify-release: $archive not listed in $sums" >&2; exit 1; }
	# Recompute and compare directly; avoids filename/path pitfalls of -c.
	expected="$(printf '%s\n' "$line" | awk '{print $1}')"
	actual="$(sha256sum "$archive" | awk '{print $1}')"
	[[ "$expected" == "$actual" ]] || {
		echo "verify-release: checksum mismatch for $archive" >&2
		echo "  expected: $expected" >&2
		echo "  actual:   $actual" >&2
		exit 1
	}
	echo "verify-release: SHA-256 OK ($actual)"
fi

# tar -O concatenates every match; the archive holds exactly one info.xml.
# GNU tar needs --wildcards for the glob, BSD tar matches by default, so try
# both spellings and keep whichever produces output.
info_xml="$(tar -xzOf "$archive" --wildcards '*/appinfo/info.xml' 2>/dev/null \
	|| tar -xzOf "$archive" '*/appinfo/info.xml' 2>/dev/null \
	|| tar -xzOf "$archive" 'appinfo/info.xml' 2>/dev/null || true)"
actual_version="$(printf '%s' "$info_xml" | sed -n 's:.*<version>\([^<]*\)</version>.*:\1:p' | head -1)"
[[ -n "$actual_version" ]] || {
	echo "verify-release: $archive has no readable appinfo/info.xml <version>" >&2
	exit 1
}
echo "verify-release: archive version $actual_version"
if [[ -n "$version" && "$actual_version" != "$version" ]]; then
	echo "verify-release: version mismatch: archive is $actual_version, expected $version" >&2
	exit 1
fi

if [[ -n "$sbom" ]]; then
	[[ -f "$sbom" ]] || { echo "verify-release: SBOM not found: $sbom" >&2; exit 1; }
	grep -q '"bomFormat"[[:space:]]*:[[:space:]]*"CycloneDX"' "$sbom" || {
		echo "verify-release: $sbom is not CycloneDX JSON" >&2; exit 1; }
	if [[ -n "$version" ]] && ! grep -q "\"version\"[[:space:]]*:[[:space:]]*\"$version\"" "$sbom"; then
		echo "verify-release: SBOM does not reference version $version" >&2
		exit 1
	fi
	echo "verify-release: SBOM OK ($(grep -c '"purl"' "$sbom" || true) components)"
fi

echo "verify-release: OK"
