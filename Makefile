# SPDX-FileCopyrightText: 2026 AlohaSocial contributors
# SPDX-License-Identifier: AGPL-3.0-or-later

app_name=eva_ai

project_dir=$(CURDIR)
build_dir=$(CURDIR)/build/artifacts
sign_dir=$(build_dir)/sign

# Read from appinfo/info.xml so it cannot drift from the released version.
version=$(shell sed -n 's/.*<version>\(.*\)<\/version>.*/\1/p' appinfo/info.xml)

# The files the app reads at runtime. Keep development-only files out of the
# App Store archive; the signed release workflow attaches this tarball.
appstore_files = \
	appinfo \
	bin \
	css \
	img \
	js \
	l10n \
	lib \
	templates \
	vendor \
	CHANGELOG.md \
	LICENSE \
	README.md

appstore_excludes = \
	/js/*.map \
	.git* \
	.DS_Store

appstore_rsync = rsync -a \
	$(foreach pattern,$(appstore_excludes),--exclude='$(pattern)') \
	$(foreach file,$(appstore_files),--include='/$(file)') \
	--exclude='/*'

# Release environment: install from lock files and build production assets.
release-setup: clean npm-ci composer

npm-ci:
	npm ci

build-js-production:
	npm run build

lint:
	@npm run lint || echo 'ESLint reported issues (advisory in this repository)'

composer:
	composer install --prefer-dist --no-dev --no-interaction --no-progress

clean:
	rm -rf $(build_dir) vendor

# Create the Nextcloud App Store package. App signing is handled separately by
# the release workflow.
appstore: release-setup lint build-js-production composer
	mkdir -p $(sign_dir)
	$(appstore_rsync) $(project_dir)/ $(sign_dir)/$(app_name)
	tar -czf $(build_dir)/$(app_name).tar.gz \
		-C $(sign_dir) $(app_name)
