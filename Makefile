IMAGE := dummyjson-users
UID := $(shell id -u)
GID := $(shell id -g)
DOCKER := docker run --rm -u $(UID):$(GID) -v "$(CURDIR)":/app -w /app $(IMAGE)

.DEFAULT_GOAL := ci

.PHONY: ci help build install test test-integration test-all coverage stan shell clean

ci: stan coverage ## Build, install, analyse and test
	@echo
	@echo "PHPStan level 9 clean, unit suite green, coverage report in build/coverage/index.html"

help: ## List available targets
	@grep -hE '^[a-z-]+:.*?## ' $(MAKEFILE_LIST) \
		| awk -F':.*?## ' '{printf "  \033[36m%-17s\033[0m %s\n", $$1, $$2}'

build: ## Build the PHP 8.4 image (pcov + composer)
	@docker build -q -t $(IMAGE) . >/dev/null

install: build ## Install composer dependencies
	@$(DOCKER) composer install --no-interaction

vendor/autoload.php:
	@$(MAKE) --no-print-directory install

test: vendor/autoload.php ## Run the unit suite (no network required)
	@$(DOCKER) vendor/bin/phpunit

test-integration: vendor/autoload.php ## Run the integration suite against the live API
	@$(DOCKER) vendor/bin/phpunit --testsuite=integration

test-all: vendor/autoload.php ## Run both suites
	@$(DOCKER) vendor/bin/phpunit --testsuite=unit,integration

test-offline: vendor/autoload.php ## Prove the unit suite needs no network
	@docker run --rm --network none -u $(UID):$(GID) -v "$(CURDIR)":/app -w /app $(IMAGE) vendor/bin/phpunit

coverage: vendor/autoload.php ## Run the unit suite with a coverage report
	@$(DOCKER) vendor/bin/phpunit --coverage-text \
		--coverage-html=build/coverage --coverage-clover=build/clover.xml

stan: vendor/autoload.php ## Run PHPStan at level 9
	@$(DOCKER) composer stan

shell: vendor/autoload.php ## Open a shell inside the container
	@docker run --rm -it -u $(UID):$(GID) -v "$(CURDIR)":/app -w /app $(IMAGE) sh

clean: build ## Remove vendor, caches and build artefacts
	@$(DOCKER) rm -rf build vendor .phpstan-cache .phpunit.cache .phpunit.result.cache
