PHP ?= php

.PHONY: build test bench doctor clean

build:
	./scripts/build-ext.sh

test: build
	$(PHP) tests/run_tests.php

bench: build
	$(PHP) bin/zendtop bench --runs=5 -- $(PHP) examples/demo_slow.php

doctor:
	$(PHP) bin/zendtop doctor

clean:
	rm -f ext/modules/zendtop.so ext/modules/php_zendtop.dll demo/*.ztp demo/*.html
