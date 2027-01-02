#!/usr/bin/env bash
# Fetch the Composer, Vue and Review stand siblings at their ecosystem.lock.json commits.
# ECOSYSTEM_USE_MAIN=1 requests main for every fetch, including Packman.
# Existing siblings are never modified. VAULTER_READ_TOKEN is passed as a header only.
set -euo pipefail

root=$(git rev-parse --show-toplevel)
workspace=$(dirname "$root")
lock="$root/ecosystem.lock.json"
repositories=(vaulter vaulter-sheets vaulter-collaboration vaulter-editor-pro agentools packman)
declare -A refs

# Validate all pins before creating any directories. Only fetch known repositories.
for repository in "${repositories[@]}"; do
    if [[ ${ECOSYSTEM_USE_MAIN:-0} == 1 ]]; then
        refs[$repository]=refs/heads/main
    elif [[ -f "$lock" ]]; then
        if ! ref=$(jq -ers --arg repo "$repository" '
            select(length == 1) | .[0][$repo] | strings | select(test("\\A[0-9a-f]{40}\\z"))
        ' "$lock"); then
            echo "checkout-ecosystem: missing or invalid commit for $repository in $lock" >&2
            exit 1
        fi
        refs[$repository]=$ref
    elif [[ $repository == packman ]]; then
        # Preserve the original Packman pin in workspaces without a lock.
        refs[$repository]=909b7472e57af20eb65e85bbc7434a2c912655bb
    else
        refs[$repository]=refs/heads/main
    fi
done

auth=()
if [[ -n "${VAULTER_READ_TOKEN:-}" ]]; then
    auth=(-c "http.https://github.com/.extraheader=Authorization: Basic $(printf 'x-access-token:%s' "$VAULTER_READ_TOKEN" | base64 -w0)")
fi

fetch_dependency() {
    local repository=$1 ref=$2
    local dest="$workspace/$repository"
    if [[ -e "$dest" ]]; then
        if [[ $ref != refs/heads/main && $(git -C "$dest" rev-parse HEAD) != "$ref" ]]; then
            echo "checkout-ecosystem: existing $dest differs from $ref" >&2
            if [[ ${CI:-} == true ]]; then
                exit 1
            fi
        fi
        echo "checkout-ecosystem: reusing $dest" >&2
        return 0
    fi
    mkdir -p "$dest"
    git -C "$dest" init -q
    if ! GIT_TERMINAL_PROMPT=0 git "${auth[@]}" -C "$dest" fetch --quiet --depth=1 "https://github.com/axiomasoft/$repository.git" "$ref"; then
        rm -rf "$dest"
        # ::error:: surfaces as an annotation on GitHub Actions and reads as a plain line elsewhere.
        echo "::error title=checkout-ecosystem::cannot read axiomasoft/$repository ($ref). It is private or missing; set VAULTER_READ_TOKEN to a token with read access to it." >&2
        exit 1
    fi
    git -C "$dest" checkout -q -b main FETCH_HEAD
}

for repository in "${repositories[@]}"; do
    fetch_dependency "$repository" "${refs[$repository]}"
done
