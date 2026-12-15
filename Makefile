PHP ?= php

.PHONY: build test bench demo doctor clean

build:
	./scripts/build-ext.sh

test: build
	$(PHP) tests/run_tests.php

bench: build
	$(PHP) bin/zendtop bench --runs=5 -- $(PHP) examples/demo_slow.php

doctor:
	$(PHP) bin/zendtop doctor

demo: build
	$(PHP) bin/zendtop run -o demo/slow.ztp --summary -- $(PHP) examples/demo_slow.php
	$(PHP) bin/zendtop run -o demo/fast.ztp --summary -- $(PHP) examples/demo_fast.php
	python3 scripts/record-demo.py

clean:
	rm -f ext/modules/zendtop.so ext/modules/php_zendtop.dll demo/*.ztp demo/*.html
