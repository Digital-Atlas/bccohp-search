#!/usr/bin/env bash
# Build dist/bccohp-search.zip (unpacks to bccohp-search/), the file sites install and update from.
set -euo pipefail
cd "$(dirname "$0")/.."
rm -rf dist && mkdir -p dist/bccohp-search
# Copy everything except repo-only files.
tar -cf - --exclude=./.git --exclude=./.github --exclude=./.gitignore --exclude=./.gitattributes \
  --exclude=./bin --exclude=./dist --exclude=.DS_Store --exclude=./CLAUDE.md . | tar -xf - -C dist/bccohp-search
(cd dist && zip -rqX bccohp-search.zip bccohp-search)
echo "Built dist/bccohp-search.zip"
