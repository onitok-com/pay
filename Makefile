.PHONY: validate test publish check

validate:
	PYTHONPATH=/home/tom/github/wellmanifest/project-ssot/src python3 -m project_ssot validate ssot/project.ssot.json
	php -l app/lib/PayConfig.php
	php -l app/lib/PayAuth.php
	php -l app/lib/PayStore.php
	php -l app/lib/PayCrypto.php
	php -l app/lib/PayRouterClient.php
	php -l app/lib/PayProviders.php
	php -l app/lib/PayRenderer.php
	php -l app/public/index.php
	php -l app/public/auth-callback.php
	php -l app/public/api.php

test: validate
	php tests/test_pay.php

publish:
	bash deploy/publish-plesk.sh

check: test
	wellman check
