.PHONY: help test lint zip release

# The release version is the plugin header's.
VERSION := $(shell sed -n 's/^ \* Version: *//p' plugin/logillo-shipping.php)

help: ## List targets
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN{FS=":.*?## "}{printf "  \033[36m%-8s\033[0m %s\n", $$1, $$2}'

test: ## Unit tests of the WordPress-free core
	php tests/run.php

lint: ## Syntax check of every PHP file
	@find plugin dev tests -name '*.php' -print0 | xargs -0 -n1 php -l > /dev/null && echo "lint ok"

zip: lint test ## dist/logillo-shipping-<version>.zip, the file a shop uploads
	rm -rf dist/logillo-shipping dist/logillo-shipping-$(VERSION).zip
	mkdir -p dist
	cp -R plugin dist/logillo-shipping
	cd dist && zip -qr logillo-shipping-$(VERSION).zip logillo-shipping -x '*.DS_Store'
	rm -rf dist/logillo-shipping
	@echo "dist/logillo-shipping-$(VERSION).zip"

release: zip ## Publish v<version> on GitHub: the zip and update.json, which shops' WordPress reads
	@php dev/release.php check
	@test -z "$$(git status --porcelain)" || { echo "release: commit everything first"; exit 1; }
	@git fetch -q origin && test "$$(git rev-parse HEAD)" = "$$(git rev-parse origin/main)" || { echo "release: push main first"; exit 1; }
	@! git ls-remote --exit-code --tags origin "refs/tags/v$(VERSION)" > /dev/null || { echo "release: v$(VERSION) is released already"; exit 1; }
	cp dist/logillo-shipping-$(VERSION).zip dist/logillo-shipping.zip
	php dev/release.php manifest > dist/update.json
	php dev/release.php notes > dist/notes.md
	gh release create "v$(VERSION)" dist/logillo-shipping.zip dist/update.json --target "$$(git rev-parse HEAD)" --title "$(VERSION)" --notes-file dist/notes.md --latest
