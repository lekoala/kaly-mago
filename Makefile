PHP ?= php
COMPOSER_BIN ?= composer
MAGO ?= vendor/bin/mago

.PHONY: help install update check test test-suite test-rules test-assertions test-fixture-scope test-sql-clock test-architecture test-architecture-incremental test-source-categories test-inventory test-explore test-why test-native-contracts test-native-probes test-native-probes-reference test-consumer test-consumer-rules test-consumer-architecture format format-check lint readability

help:
	@echo make install                       Install Composer dependencies
	@echo make update                        Update Composer dependencies
	@echo make check                         Run format and lint checks
	@echo make test                          Run the full validation gate
	@echo make test-suite                    Run the local analysis corpora
	@echo make test-rules                    Run only the rule corpus
	@echo make test-assertions               Run only the assertion analyzer corpus
	@echo make test-fixture-scope            Run only the fixture lifecycle scope corpus
	@echo make test-sql-clock                Run only the SQL clock corpus
	@echo make test-architecture             Run only the architecture corpus
	@echo make test-architecture-incremental Run the incremental architecture corpus
	@echo make test-source-categories        Run only the source category corpus
	@echo make test-inventory                Run only the inventory corpus
	@echo make test-explore                  Run only the explore CLI corpus
	@echo make test-why                      Run only the offline history lookup corpus
	@echo make test-native-contracts         Run the native Mago contract fixtures
	@echo make test-native-probes            Run native probes against the installed Mago candidate
	@echo 'make test-native-probes-reference  Reproduce the pinned Mago 1.67.0 probe baseline (MAGO override required)'
	@echo make test-consumer                 Test installation in a consumer project
	@echo make test-consumer-rules           Test the rules without any Kaly package
	@echo make test-consumer-architecture    Test architectural analysis in a consumer project
	@echo make format                        Rewrite PHP files with Mago
	@echo make readability                   Run the opt-in readability review

install:
	$(COMPOSER_BIN) install --no-interaction --no-progress --prefer-dist

update:
	$(COMPOSER_BIN) update --no-interaction --no-progress --prefer-dist

check: format-check lint

test: check test-suite test-consumer test-consumer-rules test-consumer-architecture

test-suite:
	$(PHP) tests/run.php
	$(PHP) tests/rules.php
	$(PHP) tests/assertions.php
	$(PHP) tests/fixture-scope.php
	$(PHP) tests/sql-clock.php
	$(PHP) tests/architecture.php
	$(PHP) tests/architecture-incremental.php
	$(PHP) tests/source-categories.php
	$(PHP) tests/inventory.php
	$(PHP) tests/explore.php
	$(PHP) tests/why.php
	$(PHP) tests/native-contracts.php
	$(PHP) skills/kaly-mago/scripts/native-probes.php --candidate $(PHP) $(MAGO)

test-rules:
	$(PHP) tests/rules.php

test-assertions:
	$(PHP) tests/assertions.php

test-fixture-scope:
	$(PHP) tests/fixture-scope.php

test-sql-clock:
	$(PHP) tests/sql-clock.php

test-architecture:
	$(PHP) tests/architecture.php

test-architecture-incremental:
	$(PHP) tests/architecture-incremental.php

test-source-categories:
	$(PHP) tests/source-categories.php

test-inventory:
	$(PHP) tests/inventory.php

test-explore:
	$(PHP) tests/explore.php

test-why:
	$(PHP) tests/why.php

test-native-contracts:
	$(PHP) tests/native-contracts.php

test-native-probes:
	$(PHP) skills/kaly-mago/scripts/native-probes.php --candidate $(PHP) $(MAGO)

test-native-probes-reference:
	$(PHP) skills/kaly-mago/scripts/native-probes.php $(PHP) $(MAGO)

test-consumer:
	$(PHP) tests/run.php --consumer

test-consumer-rules:
	$(PHP) tests/consumer-rules.php

test-consumer-architecture:
	$(PHP) tests/consumer-architecture.php

format:
	$(PHP) $(MAGO) fmt src tests skills/kaly-mago/scripts

format-check:
	$(PHP) $(MAGO) fmt --check src tests skills/kaly-mago/scripts

lint:
	$(PHP) $(MAGO) lint --minimum-report-level warning src

readability:
	$(PHP) $(MAGO) --config mago-readability.toml lint \
		--only no-assign-in-condition,no-nested-ternary,no-multi-assignments,excessive-nesting,prefer-early-return,cyclomatic-complexity,excessive-parameter-list,halstead,excessive-method-length,excessive-npath-complexity,kaly/complex-condition,kaly/hidden-mutation,kaly/civil-day-duration-comparison,kaly/artificial-day-end,kaly/ambiguous-midnight-boundary \
		--minimum-fail-level error \
		--minimum-report-level help \
		--reporting-format short \
		src
