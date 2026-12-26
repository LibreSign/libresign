# SPDX-FileCopyrightText: 2020-2026 LibreCode coop and contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

# Dependencies:
# * make
# * npm
# * curl: used if phpunit and composer are not installed to fetch them from the web
# * tar: for building the archive

app_name=$(notdir $(CURDIR))
project_directory=$(CURDIR)/../$(app_name)
build_tools_directory=$(CURDIR)/build/tools
appstore_build_directory=$(CURDIR)/build/artifacts
appstore_package_name=$(appstore_build_directory)/$(app_name)
appstore_sign_dir=$(appstore_build_directory)/sign
cert_dir=$(build_tools_directory)/certificates
nextcloud_directory=$(CURDIR)/../nextcloud
release_version=$(shell sed -n 's:.*<version>\([^<]*\)</version>.*:\1:p' appinfo/info.xml)
release_major=$(word 1,$(subst ., ,$(release_version)))
release_changelog=$(CURDIR)/docs/changelogs/changelog-$(release_major).md
npm=$(shell which npm 2> /dev/null)
composer=$(shell which composer 2> /dev/null)
ifneq (,$(wildcard $(nextcloud_directory)/occ))
	occ=php $(nextcloud_directory)/occ
else ifneq (,$(wildcard $(CURDIR)/../../occ))
	occ=php $(CURDIR)/../../occ
endif

all: dev-setup build-js-production
serve: dev-setup watch-js

# Make is the discoverable project task interface. Composer and npm scripts
# remain the implementation source of truth for PHP and frontend tooling.
.PHONY: help
help:
	@printf '%s\n' \
		'LibreSign development targets:' \
		'  dev-setup          install development dependencies' \
		'  dev-reset          remove development dependencies and reinstall them' \
		'  hooks-install      install local Git hooks' \
		'  build-js           build frontend assets for development' \
		'  build-js-production build production frontend assets' \
		'  watch-js           rebuild frontend assets while editing' \
		'  test-unit          run PHPUnit unit tests (PHPUNIT_ARGS=...)' \
		'  test-integration   run PHPUnit runtime tests (PHPUNIT_ARGS=...)' \
		'  test-frontend      run Vitest (VITEST_ARGS=...)' \
		'  test-behat         run Behat (BEHAT_ARGS=...)' \
		'  test-e2e           run Playwright (PLAYWRIGHT_ARGS=...)' \
		'  lint               run ESLint' \
		'  stylelint          run Stylelint' \
		'  lint-php           run PHP syntax checks' \
		'  cs-check           run PHP-CS-Fixer in check mode' \
		'  typecheck          run TypeScript checks' \
		'  static-analysis    run Psalm' \
		'  check              run non-runtime pre-PR checks'

# Installs and updates the composer dependencies. If composer is not installed
# a copy is fetched from the web
.PHONY: composer
composer:
ifeq (,$(composer))
	@echo "No composer command available, downloading a copy from the web"
	mkdir -p $(build_tools_directory)
	curl -sS https://getcomposer.org/installer | php
	mv composer.phar $(build_tools_directory)
	php $(build_tools_directory)/composer.phar install --prefer-dist
else
	composer install --prefer-dist
endif

# Dev env management
.PHONY: dev-setup dev-reset npm-install hooks-install
dev-setup: composer npm-install

dev-reset: clean-dev composer npm-install

npm-install:
	npm ci

hooks-install:
	@if command -v lefthook >/dev/null 2>&1; then \
		version=$$(lefthook version 2>/dev/null | head -n 1 | sed 's/^v//'); \
		case "$$version" in 2.3.3-*) echo "hooks-install: lefthook on PATH is '$$version', a prerelease of 2.3.3; update or remove it first." >&2; exit 1;; esac; \
		if ! printf '%s\n' "$$version" | awk -F. 'BEGIN { ok = 0 } { if (($$1 + 0) > 2 || (($$1 + 0) == 2 && (($$2 + 0) > 3 || (($$2 + 0) == 3 && ($$3 + 0) >= 3)))) ok = 1 } END { exit !ok }'; then \
			echo "hooks-install: lefthook on PATH is '$$version', but lefthook.yml requires >= 2.3.3; update or remove it first." >&2; \
			exit 1; \
		fi; \
	fi
	npx lefthook@2.3.3 install

# Building
build-js:
	npm run dev

build-js-production:
	npm run build

watch-js:
	npm run watch

# Linting and static analysis
.PHONY: lint lint-fix stylelint lint-php cs-check typecheck static-analysis
lint:
	npm run lint

lint-fix:
	npm run lint:fix
	npm run stylelint:fix

stylelint:
	npm run stylelint

lint-php:
	composer lint

cs-check:
	composer cs:check

typecheck:
	npm run ts:check

static-analysis:
	composer psalm
	composer phpstan

# Cleaning
.PHONY: clean clean-dev
clean:
	rm -rf js/
	rm -rf $(appstore_build_directory)

clean-dev:
	rm -rf node_modules
	rm -rf vendor
	rm -rf $(appstore_build_directory)

# Test command surface.
# Optional arguments can be passed without having to know the underlying tool:
#   make test-unit PHPUNIT_ARGS='--filter CrlServiceTest'
#   make test-frontend VITEST_ARGS='src/tests/path/to/spec.ts'
#   make test-behat BEHAT_ARGS='features/path.feature:42 -v'
#   make test-e2e PLAYWRIGHT_ARGS='playwright/e2e/path.spec.ts'
.PHONY: test test-unit test-integration test-frontend test-behat test-e2e check
test: test-unit

test-unit:
	composer test:unit $(if $(PHPUNIT_ARGS),-- $(PHPUNIT_ARGS),)

test-integration:
	composer test:integration $(if $(PHPUNIT_ARGS),-- $(PHPUNIT_ARGS),)

test-frontend:
	npm test $(if $(VITEST_ARGS),-- $(VITEST_ARGS),)

test-behat:
	vendor-bin/behat/vendor/bin/behat $(BEHAT_ARGS)

test-e2e:
	npm run test:e2e $(if $(PLAYWRIGHT_ARGS),-- $(PLAYWRIGHT_ARGS),)

# Pre-PR validation that does not require browser or mutable integration state.
# Runtime suites remain explicit through test-integration, test-behat and test-e2e.
check: lint stylelint lint-php cs-check typecheck static-analysis test-unit test-frontend

.PHONY: update-workflows
update-workflows:
	@echo "Updating GitHub workflows from the Nextcloud template repository..."
	@if [ ! -d ./.github/workflows/ ]; then \
		echo "Error: .github/workflows does not exist"; \
		exit 1; \
	fi
	@temp=$(mktemp -d); \
	git clone --depth=1 https://github.com/nextcloud/.github.git "$temp"; \
	rsync -vr --existing --include='*/' --include='*.yml' --exclude='*' "$temp/workflow-templates/" ./.github/workflows/; \
	rm -rf "$temp"; \
	echo "Workflows updated successfully."

updateocp:
	php -r 'if (shell_exec("diff -qr ../../lib/public/ vendor/nextcloud/ocp/OCP/")) {\exec("rm -rf vendor/nextcloud/ocp/OCP/");\exec("cp -r ../../lib/public vendor/nextcloud/ocp/OCP/");}'

.PHONY: verify-release-metadata
verify-release-metadata:
	@test -n "$(release_version)" || (echo "Unable to read app version from appinfo/info.xml" >&2; exit 1)
	@test -f "$(release_changelog)" || (echo "Missing changelog for app major $(release_major): $(release_changelog)" >&2; exit 1)

.PHONY: print-release-changelog
print-release-changelog: verify-release-metadata
	@printf '%s\n' "docs/changelogs/changelog-$(release_major).md"

# Builds the source package for the app store, ignores php and js tests
.PHONY: appstore
appstore: verify-release-metadata
	rm -rf $(appstore_build_directory)
	mkdir -p $(appstore_sign_dir)/$(app_name)
	cp -r \
		appinfo \
		composer \
		css \
		img \
		js \
		l10n \
		lib \
		templates \
		vendor \
		3rdparty \
		openapi*.json \
		$(appstore_sign_dir)/$(app_name)
	cp $(release_changelog) $(appstore_sign_dir)/$(app_name)/CHANGELOG.md
	if [ -d dist ]; then \
		cp -r dist $(appstore_sign_dir)/$(app_name)/; \
	fi
	rm -rf $(appstore_sign_dir)/$(app_name)/img/screenshot/
	rm -rf $(appstore_sign_dir)/$(app_name)/3rdparty/.git
	rm -rf $(appstore_sign_dir)/$(app_name)/3rdparty/.github
	rm -rf $(appstore_sign_dir)/$(app_name)/3rdparty/vendor
	rm -rf $(appstore_sign_dir)/$(app_name)/3rdparty/vendor-bin
	rm -rf $(appstore_sign_dir)/$(app_name)/3rdparty/scoper.inc.php
	mkdir -p $(appstore_sign_dir)/$(app_name)/tests/php/fixtures/pdfs
	cp tests/php/fixtures/pdfs/small_valid.pdf $(appstore_sign_dir)/$(app_name)/tests/php/fixtures/pdfs

	mkdir -p $(cert_dir)
	$(MAKE) --no-print-directory _appstore-nextcloud-setup

	if [ -f $(cert_dir)/$(app_name).key ]; then \
		set -e; \
		curl -o $(cert_dir)/$(app_name).crt \
			"https://raw.githubusercontent.com/nextcloud/app-certificate-requests/master/$(app_name)/$(app_name).crt"; \
		$(occ) libresign:install --all --all-distros --architecture=aarch64; \
		$(occ) libresign:install --all --all-distros --architecture=x86_64; \
		echo "Signing setup files…"; \
		$(occ) config:system:set debug --value true --type boolean; \
		$(occ) libresign:developer:sign-setup \
			--privateKey=$(cert_dir)/$(app_name).key \
			--certificate=$(cert_dir)/$(app_name).crt; \
		cp -r appinfo $(appstore_sign_dir)/$(app_name); \
		chmod -R a+w $(appstore_sign_dir)/$(app_name); \
		echo "Signing app files…"; \
		$(occ) integrity:sign-app \
			--privateKey=$(cert_dir)/$(app_name).key\
			--certificate=$(cert_dir)/$(app_name).crt\
			--path=$(appstore_sign_dir)/$(app_name); \
	fi
	tar -czf $(appstore_package_name).tar.gz \
		-C $(appstore_sign_dir) $(app_name)

	@if [ -f $(cert_dir)/$(app_name).key ]; then \
		echo "Signing package…"; \
		openssl dgst -sha512 -sign $(cert_dir)/$(app_name).key $(appstore_package_name).tar.gz | openssl base64; \
	fi

# Internal step of appstore, kept as a target so it can be tested on its own
# (tests/ci/). Prepares the Nextcloud instance that signs the release; it only
# runs on GitHub Actions when the app private key is present.
.PHONY: _appstore-nextcloud-setup
_appstore-nextcloud-setup:
	if [ -f $(cert_dir)/$(app_name).key ] && [ "$(GITHUB_ACTIONS)" = "true" ]; then \
		set -e; \
		echo "⌛️ Starting Nextcloud setup..."; \
		mkdir $(nextcloud_directory)/data; \
		ln -s $(CURDIR) $(nextcloud_directory)/apps/libresign; \
		$(occ) maintenance:install \
			--verbose \
			--database=sqlite \
			--database-name=nextcloud \
			--database-host=127.0.0.1 \
			--database-user=root \
			--database-pass=rootpassword \
			--admin-user admin \
			--admin-pass admin; \
		$(occ) --version; \
		$(occ) app:enable --force libresign; \
		echo "🏁 Setup finished"; \
	fi

# Package contract, mirroring package.required_paths and package.forbidden_paths
# in .nextcloud-release.yml. Required files must be archive entries of their
# own; a directory with the same name does not satisfy them.
appstore_required_files=appinfo/info.xml openapi.json openapi-administration.json openapi-full.json CHANGELOG.md
appstore_required_dirs=composer css img js l10n lib templates vendor 3rdparty
appstore_forbidden_paths=.git .github .devcontainer .patches build docs node_modules playwright src vendor-bin img/screenshot 3rdparty/.git 3rdparty/.github 3rdparty/vendor 3rdparty/vendor-bin 3rdparty/scoper.inc.php

.PHONY: verify-appstore-package
verify-appstore-package: verify-release-metadata
	test -f $(appstore_sign_dir)/$(app_name)/CHANGELOG.md
	cmp $(release_changelog) $(appstore_sign_dir)/$(app_name)/CHANGELOG.md
	test -d $(appstore_sign_dir)/$(app_name)/css
	test -d $(appstore_sign_dir)/$(app_name)/js
	find \
		$(appstore_sign_dir)/$(app_name)/js \
		$(appstore_sign_dir)/$(app_name)/dist \
		-maxdepth 1 -name 'pdf.worker.min-*.mjs' 2>/dev/null | grep -q .
	if [ -d dist ]; then \
		test -d $(appstore_sign_dir)/$(app_name)/dist; \
	fi
	if [ "$${REQUIRE_SETUP_SIGNATURES:-false}" = "true" ]; then \
		setup_signature_count=$$(tar -tzf $(appstore_package_name).tar.gz | grep -E -c '^$(app_name)/appinfo/install-.*\.json$$' || true); \
		test "$$setup_signature_count" -eq 10 || (echo "Expected 10 setup integrity metadata files in app store package, found $$setup_signature_count" >&2; exit 1); \
	fi
	@package_paths=$$(tar -tzf $(appstore_package_name).tar.gz) || { echo "Unable to read $(appstore_package_name).tar.gz" >&2; exit 1; }; \
	has_path() { printf '%s\n' "$$package_paths" | awk -v path="$(app_name)/$$1" '$$0 == path || index($$0, path "/") == 1 { found = 1 } END { exit !found }'; }; \
	has_file() { printf '%s\n' "$$package_paths" | grep -Fqx "$(app_name)/$$1"; }; \
	has_dir() { printf '%s\n' "$$package_paths" | awk -v path="$(app_name)/$$1/" 'index($$0, path) == 1 { found = 1 } END { exit !found }'; }; \
	outside=$$(printf '%s\n' "$$package_paths" | grep -v '^$(app_name)/' || true); \
	test -z "$$outside" || { echo "App store package has entries outside $(app_name)/: $$outside" >&2; exit 1; }; \
	for path in $(appstore_required_files); do \
		has_file "$$path" || { echo "App store package is missing $$path" >&2; exit 1; }; \
	done; \
	for path in $(appstore_required_dirs); do \
		has_dir "$$path" || { echo "App store package is missing $$path" >&2; exit 1; }; \
	done; \
	for path in $(appstore_forbidden_paths); do \
		! has_path "$$path" || { echo "App store package must not contain $$path" >&2; exit 1; }; \
	done
