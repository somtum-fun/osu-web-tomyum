#!/usr/bin/env bash
# docker/notification-server/build.sh: our osu-notification-server image (the websocket lazer and the website use for
# notifications and chat).
#
#   docker/notification-server/build.sh [ENGINE]      ENGINE: docker (default), or e.g. "sudo podman"
#
# ppy's own images: :latest is 2025.407.0 on Node 18 (end of life), and :master (Node 26, ESM) breaks every OAuth
# socket: `import * as jwt from 'jsonwebtoken'` leaves jwt.verify undefined under ESM ("jwt.verify is not a
# function"), so lazer can't connect. This builds ppy's pinned commit with that one import fixed, tagged
# tomyum/osu-notification-server:<ppy short sha>-jwt.
set -euo pipefail

PPY_SHA=b0271b7c60b64de31e2c04b0a8ea8033923e27d9   # ppy master 2026-10-27 (Node 26), "Merge pull request #62"
TAG="tomyum/osu-notification-server:${PPY_SHA:0:7}-jwt"
read -r -a ENG <<<"${1:-docker}"

work=$(mktemp -d); trap 'rm -rf "$work"' EXIT
git clone -q https://github.com/ppy/osu-notification-server.git "$work/src"
git -C "$work/src" checkout -q "$PPY_SHA"

f="$work/src/src/oauth-verifier.ts"
grep -q "^import \* as jwt from 'jsonwebtoken';$" "$f" || { echo "the jsonwebtoken import changed upstream: check $f" >&2; exit 1; }
sed -i "s/^import \* as jwt from 'jsonwebtoken';$/import jwt from 'jsonwebtoken';/" "$f"

"${ENG[@]}" build -q -t "$TAG" --label "org.opencontainers.image.revision=$PPY_SHA" \
	--label "tomyum.patch=jsonwebtoken default import" "$work/src"
echo "built $TAG"
