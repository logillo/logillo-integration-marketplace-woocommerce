.PHONY: help test lint zip

# The release version is the plugin header's.
VERSION := $(shell sed -n 's/^ \* Version: *//p' plugin/logillo-shipping.php)

help: ## List targets
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN{FS=":.*?## "}{printf "  \033[36m%-6s\033[0m %s\n", $$1, $$2}'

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
