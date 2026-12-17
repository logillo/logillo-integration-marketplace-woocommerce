.PHONY: help test lint deps i18n zip e2e release

# The release version is the plugin header's.
VERSION := $(shell sed -n 's/^ \* Version: *//p' plugin/logillo-shipping.php)
# The stand-in Logillo API, from the library's checkout next to this one.
MOCK ?= ../logillo-library-php-marketplace/dev/mock-api.php

help: ## List targets
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN{FS=":.*?## "}{printf "  \033[36m%-8s\033[0m %s\n", $$1, $$2}'

deps: ## Install the locked dependencies (the shared library) into plugin/vendor
	@cd plugin && composer install -q --no-dev

test: ## Unit tests of the release facts (the shared core's are the library's)
	php tests/run.php

lint: ## Syntax check of every PHP file of the plugin's own
	@find plugin dev tests -name '*.php' -not -path 'plugin/vendor/*' -print0 | xargs -0 -n1 php -l > /dev/null && echo "lint ok"

POT := plugin/languages/logillo-shipping.pot
WPCLI := docker run --rm --user "$$(id -u):$$(id -g)" -v "$(CURDIR):/work" -w /work wordpress:cli-php8.3 wp

i18n: ## Refresh the translation template, merge it into each language's .po, compile them
	@$(WPCLI) i18n make-pot plugin $(POT).new --domain=logillo-shipping --slug=logillo-shipping --exclude=languages,vendor \
		--headers='{"Report-Msgid-Bugs-To":"https://github.com/logillo/logillo-integration-marketplace-woocommerce/issues"}' > /dev/null
	@if [ -f $(POT) ] && [ "$$(grep -v POT-Creation-Date $(POT))" = "$$(grep -v POT-Creation-Date $(POT).new)" ]; then rm $(POT).new; else mv $(POT).new $(POT); fi
	@for po in plugin/languages/*.po; do \
		msgmerge --quiet --update --backup=off --no-fuzzy-matching "$$po" $(POT) && \
		msgfmt --check -o "$${po%.po}.mo" "$$po" && \
		printf '%s: ' "$$po" && msgfmt --statistics -o /dev/null "$$po"; \
	done
	@$(WPCLI) i18n make-php plugin/languages > /dev/null

zip: deps lint test ## dist/logillo-shipping-<version>.zip, the file a shop uploads (with vendor/)
	rm -rf dist/logillo-shipping dist/logillo-shipping-$(VERSION).zip
	mkdir -p dist
	cp -R plugin dist/logillo-shipping
	cd dist && zip -qr logillo-shipping-$(VERSION).zip logillo-shipping -x '*.DS_Store'
	rm -rf dist/logillo-shipping
	@echo "dist/logillo-shipping-$(VERSION).zip"

e2e: zip ## End-to-end tests in a real browser on a fresh shop, against the stand-in API (e2e/run.sh)
	cd e2e && npm ci --silent && npx playwright install chromium > /dev/null
	MOCK=$(abspath $(MOCK)) e2e/run.sh

release: zip ## Publish v<version> on GitHub: the zip and update.json, which shops' WordPress reads
	@php dev/release.php check
	@cd plugin && composer show logillo/marketplace-core | grep -Eq '^versions : \* v?[0-9]+\.[0-9]+\.[0-9]+$$' || { echo "release: lock logillo/marketplace-core to a released version"; exit 1; }
	@! $(MAKE) -s i18n 2>&1 | grep -E 'untranslated|fuzzy' || { echo "release: translate every text first"; exit 1; }
	@test -z "$$(git status --porcelain)" || { echo "release: commit everything first"; exit 1; }
	@git fetch -q origin && test "$$(git rev-parse HEAD)" = "$$(git rev-parse origin/main)" || { echo "release: push main first"; exit 1; }
	@! git ls-remote --exit-code --tags origin "refs/tags/v$(VERSION)" > /dev/null || { echo "release: v$(VERSION) is released already"; exit 1; }
	cp dist/logillo-shipping-$(VERSION).zip dist/logillo-shipping.zip
	php dev/release.php manifest > dist/update.json
	php dev/release.php notes > dist/notes.md
	gh release create "v$(VERSION)" dist/logillo-shipping.zip dist/update.json --target "$$(git rev-parse HEAD)" --title "$(VERSION)" --notes-file dist/notes.md --latest
