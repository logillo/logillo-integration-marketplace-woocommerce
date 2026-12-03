.PHONY: help test lint lib i18n zip release

# The release version is the plugin header's.
VERSION := $(shell sed -n 's/^ \* Version: *//p' plugin/logillo-shipping.php)

help: ## List targets
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN{FS=":.*?## "}{printf "  \033[36m%-8s\033[0m %s\n", $$1, $$2}'

test: ## Unit tests of the release facts (the shared core's are the library's)
	php tests/run.php

lint: ## Syntax check of every PHP file
	@find plugin dev tests -name '*.php' -print0 | xargs -0 -n1 php -l > /dev/null && echo "lint ok"

LIB ?= ../logillo-library-php-marketplace

lib: ## Copy the shared library (logillo-library-php-marketplace) into plugin/lib, and its mock API into dev/
	@test -d $(LIB)/src || { echo "lib: no library at $(LIB)"; exit 1; }
	@mkdir -p plugin/lib
	@cp $(LIB)/src/*.php plugin/lib/
	@perl -0pi -e "s/^namespace Logillo\\\\Marketplace;\n/namespace Logillo\\\\Marketplace;\n\ndefined( 'ABSPATH' ) || exit;\n/m" plugin/lib/*.php
	@cp $(LIB)/dev/mock-api.php dev/mock-api.php
	@echo "lib: $$(git -C $(LIB) describe --always --dirty 2>/dev/null || echo uncommitted)"

POT := plugin/languages/logillo-shipping.pot
WPCLI := docker run --rm --user "$$(id -u):$$(id -g)" -v "$(CURDIR):/work" -w /work wordpress:cli-php8.3 wp

i18n: ## Refresh the translation template, merge it into each language's .po, compile them
	@$(WPCLI) i18n make-pot plugin $(POT).new --domain=logillo-shipping --slug=logillo-shipping --exclude=languages \
		--headers='{"Report-Msgid-Bugs-To":"https://github.com/logillo/logillo-integration-marketplace-woocommerce/issues"}' > /dev/null
	@if [ -f $(POT) ] && [ "$$(grep -v POT-Creation-Date $(POT))" = "$$(grep -v POT-Creation-Date $(POT).new)" ]; then rm $(POT).new; else mv $(POT).new $(POT); fi
	@for po in plugin/languages/*.po; do \
		msgmerge --quiet --update --backup=off --no-fuzzy-matching "$$po" $(POT) && \
		msgfmt --check -o "$${po%.po}.mo" "$$po" && \
		printf '%s: ' "$$po" && msgfmt --statistics -o /dev/null "$$po"; \
	done
	@$(WPCLI) i18n make-php plugin/languages > /dev/null

zip: lint test ## dist/logillo-shipping-<version>.zip, the file a shop uploads
	rm -rf dist/logillo-shipping dist/logillo-shipping-$(VERSION).zip
	mkdir -p dist
	cp -R plugin dist/logillo-shipping
	cd dist && zip -qr logillo-shipping-$(VERSION).zip logillo-shipping -x '*.DS_Store'
	rm -rf dist/logillo-shipping
	@echo "dist/logillo-shipping-$(VERSION).zip"

release: zip ## Publish v<version> on GitHub: the zip and update.json, which shops' WordPress reads
	@$(MAKE) -s lib
	@php dev/release.php check
	@! $(MAKE) -s i18n 2>&1 | grep -E 'untranslated|fuzzy' || { echo "release: translate every text first"; exit 1; }
	@test -z "$$(git status --porcelain)" || { echo "release: commit everything first"; exit 1; }
	@git fetch -q origin && test "$$(git rev-parse HEAD)" = "$$(git rev-parse origin/main)" || { echo "release: push main first"; exit 1; }
	@! git ls-remote --exit-code --tags origin "refs/tags/v$(VERSION)" > /dev/null || { echo "release: v$(VERSION) is released already"; exit 1; }
	cp dist/logillo-shipping-$(VERSION).zip dist/logillo-shipping.zip
	php dev/release.php manifest > dist/update.json
	php dev/release.php notes > dist/notes.md
	gh release create "v$(VERSION)" dist/logillo-shipping.zip dist/update.json --target "$$(git rev-parse HEAD)" --title "$(VERSION)" --notes-file dist/notes.md --latest
