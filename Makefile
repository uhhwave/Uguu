BUN ?= bun
PHP ?= php
COMPOSER ?= composer
JQ ?= jq
TAR ?= tar
MAKE ?= make

CONF := src/config.json
RAW_DESTDIR := $(if $(strip $(DESTDIR)),$(strip $(DESTDIR)),$(shell $(JQ) -r '.dest // "dist"' $(CONF)))
INSTALL_DIR := $(abspath $(RAW_DESTDIR))

PKG_VERSION := $(shell $(JQ) -r '.pkgVersion' $(CONF))
PAGES := $(shell $(JQ) -r '.pages[]' $(CONF))
HTML_UNMIN := $(patsubst %.ejs,build/html/unmin/%.html,$(PAGES))
HTML_MIN := $(patsubst build/html/unmin/%.html,build/html/min/%.html,$(HTML_UNMIN))
JS_SRC := $(wildcard src/static/js/*.js)
JS_MIN := $(patsubst src/static/js/%.js,build/js/%.min.js,$(JS_SRC))
CSS_SRC := $(wildcard src/static/css/*.css)
CSS_MIN := $(patsubst src/static/css/%.css,build/css/%.min.css,$(CSS_SRC))
PHP_BUILD := $(patsubst src/static/php/%.php,build/public/%.php,$(wildcard src/static/php/*.php))
CLASS_BUILD := $(patsubst src/Classes/%.php,build/Classes/%.php,$(wildcard src/Classes/*.php))
BIN_BUILD := $(patsubst src/bin/%.php,build/bin/%.php,$(wildcard src/bin/*.php))
IMG_BUILD := $(patsubst src/static/img/%,build/img/%,$(wildcard src/static/img/*.avif src/static/img/*.png src/static/img/grills/*.avif src/static/img/grills/*.png))
FONT_FILES := $(wildcard uguu-font-assets/fonts/*)
FONT_BUILD := $(patsubst uguu-font-assets/fonts/%,build/public/fonts/%,$(FONT_FILES))
CATBOY_BUILD := $(patsubst catboys/%,build/public/img/catboys/%,$(wildcard catboys/*))
PHP_LINT_FILES := $(shell find src -type f -name '*.php' -not -path '*/vendor/*')
# Locally apcu may only be enabled via tests/php-conf.d; in the image it is
# loaded system-wide, so do not override PHP_INI_SCAN_DIR there.
HAS_APCU := $(shell $(PHP) -r 'exit(extension_loaded("apcu") ? 0 : 1);' && echo yes)
COMPOSER_PHP_ENV := $(if $(HAS_APCU),,PHP_INI_SCAN_DIR=$(CURDIR)/tests/php-conf.d)

.NOTPARALLEL:

.PHONY: all prod development build-prod build-dev builddirs ejs minify \
        copy-img copy-fonts copy-catboys copy-php copy-bin \
        copy-benchmarks check-var check-dest installdirs install install-dev \
        dist clean uninstall test test-e2e test-nginx test-browser

all: build-prod

prod:
	$(BUN) install --frozen-lockfile
	$(MAKE) build-prod

development:
	$(BUN) install --frozen-lockfile
	$(MAKE) build-dev

check-var: check-dest
	@test -n "$(CURDIR)" || { echo "CURDIR is empty" >&2; exit 1; }

check-dest:
	@if [ '$(origin DESTDIR)' != 'undefined' ] && [ -z '$(strip $(DESTDIR))' ]; then echo "Refusing empty DESTDIR" >&2; exit 1; fi
	@case '$(RAW_DESTDIR)' in *'..'*) echo "Refusing DESTDIR with parent traversal: $(RAW_DESTDIR)" >&2; exit 1;; esac
	@case '$(INSTALL_DIR)' in ''|'/'|'.'|'..') echo "Refusing unsafe DESTDIR: $(RAW_DESTDIR)" >&2; exit 1;; esac
	@test '$(INSTALL_DIR)' != '$(CURDIR)' || { echo "Refusing DESTDIR equal to the project root" >&2; exit 1; }

builddirs: check-var
	rm -rf $(CURDIR)/build
	mkdir -p $(CURDIR)/build/html/min $(CURDIR)/build/html/unmin \
	         $(CURDIR)/build/js $(CURDIR)/build/css $(CURDIR)/build/public/fonts \
	         $(CURDIR)/build/img/grills $(CURDIR)/build/img/catboys \
	         $(CURDIR)/build/Classes $(CURDIR)/build/bin \
	         $(CURDIR)/build/Benchmarks

build/html/unmin/%.html: src/templates/%.ejs $(CONF) $(wildcard src/templates/partials/*.ejs)
	@mkdir -p $(dir $@)
	$(BUN) node_modules/ejs/bin/cli.js -f $(CONF) $< -o $@

ejs: $(HTML_UNMIN)

build/html/min/%.html: build/html/unmin/%.html
	@mkdir -p $(dir $@)
	$(BUN) node_modules/@node-minify/cli/dist/cli.mjs --compressor html-minifier --input $< --output $@

build/js/%.min.js: src/static/js/%.js
	@mkdir -p $(dir $@)
	$(BUN) node_modules/@node-minify/cli/dist/cli.mjs --compressor uglify-es --input $< --output $@

build/css/%.min.css: src/static/css/%.css
	@mkdir -p $(dir $@)
	$(BUN) node_modules/@node-minify/cli/dist/cli.mjs --compressor cssnano --input $< --output $@

minify: $(HTML_MIN) $(JS_MIN) $(CSS_MIN)

build/img/%: src/static/img/%
	@mkdir -p $(dir $@)
	cp -v $< $@

copy-img: $(IMG_BUILD)
	bash ./pngcompression.sh "$(CURDIR)"

build/public/fonts.css: uguu-font-assets/fonts.css
	@mkdir -p $(dir $@)
	cp -v $< $@

build/public/fonts/%: uguu-font-assets/fonts/%
	@mkdir -p $(dir $@)
	cp -v $< $@

copy-fonts: build/public/fonts.css $(FONT_BUILD)

build/public/img/catboys/%: catboys/%
	@mkdir -p $(dir $@)
	cp -v $< $@

copy-catboys: $(CATBOY_BUILD)

build/public/%.php: src/static/php/%.php
	@mkdir -p $(dir $@)
	cp -v $< $@

build/Classes/%.php: src/Classes/%.php
	@mkdir -p $(dir $@)
	cp -v $< $@

copy-php: $(PHP_BUILD) $(CLASS_BUILD)

build/bin/%.php: src/bin/%.php
	@mkdir -p $(dir $@)
	cp -v $< $@

copy-bin: $(BIN_BUILD)

copy-benchmarks: check-var
	@mkdir -p $(CURDIR)/build/Benchmarks
	cp -v $(CURDIR)/src/Benchmarks/*.php $(CURDIR)/src/Benchmarks/file.jpg $(CURDIR)/src/Benchmarks/runBenchmark.sh $(CURDIR)/build/Benchmarks/

build-prod: builddirs ejs minify copy-img copy-fonts copy-catboys copy-php copy-bin

build-dev: build-prod copy-benchmarks

installdirs: check-var
	mkdir -p $(INSTALL_DIR)/public $(INSTALL_DIR)/Classes $(INSTALL_DIR)/bin

install: check-var
	rm -rf $(INSTALL_DIR)
	mkdir -p $(INSTALL_DIR)/public $(INSTALL_DIR)/Classes $(INSTALL_DIR)/bin
	cp -v build/html/min/*.html $(INSTALL_DIR)/public/
	cp -v build/js/*.min.js $(INSTALL_DIR)/public/
	cp -v build/css/*.min.css $(INSTALL_DIR)/public/
	cp -v build/public/*.css $(INSTALL_DIR)/public/
	cp -rv build/public/fonts $(INSTALL_DIR)/public/
	cp -rv build/img $(INSTALL_DIR)/public/
	cp -rv build/public/img $(INSTALL_DIR)/public/
	cp -v build/public/*.php $(INSTALL_DIR)/public/
	cp -v $(CONF) $(INSTALL_DIR)/config.json
	cp -v src/composer.json $(INSTALL_DIR)/composer.json
	cp -v src/composer.lock $(INSTALL_DIR)/composer.lock
	cp -rv build/Classes $(INSTALL_DIR)/
	cp -rv build/bin $(INSTALL_DIR)/
	cd $(INSTALL_DIR) && $(COMPOSER_PHP_ENV) $(COMPOSER) install --no-dev --no-interaction --optimize-autoloader
	bash ./compress.sh "$(INSTALL_DIR)/public/"

install-dev: check-var
	rm -rf $(INSTALL_DIR)
	mkdir -p $(INSTALL_DIR)/public $(INSTALL_DIR)/Classes $(INSTALL_DIR)/bin
	cp -v build/html/min/*.html $(INSTALL_DIR)/public/
	cp -v build/js/*.min.js $(INSTALL_DIR)/public/
	cp -v build/css/*.min.css $(INSTALL_DIR)/public/
	cp -v build/public/*.css $(INSTALL_DIR)/public/
	cp -rv build/public/fonts $(INSTALL_DIR)/public/
	cp -rv build/img $(INSTALL_DIR)/public/
	cp -rv build/public/img $(INSTALL_DIR)/public/
	cp -v build/public/*.php $(INSTALL_DIR)/public/
	cp -v $(CONF) $(INSTALL_DIR)/config.json
	cp -v src/composer.json $(INSTALL_DIR)/composer.json
	cp -v src/composer.lock $(INSTALL_DIR)/composer.lock
	cp -rv build/Classes $(INSTALL_DIR)/
	cp -rv build/bin $(INSTALL_DIR)/
	cd $(INSTALL_DIR) && $(COMPOSER_PHP_ENV) $(COMPOSER) install --no-interaction --optimize-autoloader
	bash ./compress.sh "$(INSTALL_DIR)/public/"

dist: check-var
	@tmp=$$(mktemp -d); \
	$(MAKE) install DESTDIR="$$tmp/uguu-$(PKG_VERSION)" && \
	if [ -d "$$tmp/uguu-$(PKG_VERSION)" ]; then \
	  $(TAR) cJf "uguu-$(PKG_VERSION).tar.xz" -C "$$tmp" "uguu-$(PKG_VERSION)"; \
	fi; \
	rm -rf "$$tmp"

clean: check-var
	rm -rvf $(CURDIR)/node_modules $(CURDIR)/build

uninstall: check-var
	rm -rvf $(INSTALL_DIR)

test:
	@for f in $(PHP_LINT_FILES); do $(PHP) -l "$$f" >/dev/null || exit 1; done
	PHP_INI_SCAN_DIR=tests/php-conf.d $(PHP) src/vendor/bin/phpunit -c phpunit.xml

test-e2e:
	bash tests/e2e.sh

test-nginx:
	bash tests/nginx-smoke.sh

test-browser:
	bash tests/browser-smoke.sh
