# Local test execution

1. Start Selenium:

   `java -Djava.awt.headless=true -jar ~/Selenium/selenium-server-4.33.0.jar standalone`

2. Execute Acceptance Testsuite

   * `.Build/vendor/bin/codecept run acceptance --env local -c .Build/Acceptance/AcceptanceTestsChrome.yml`
   * `.Build/vendor/bin/codecept run acceptance --env local -c .Build/Acceptance/AcceptanceTestsPhpBrowser.yml`

3. Replay protection

   The test suites must be executed twice: with disabled replay protection (skip group `replay-protection`)
   and with enabled replay protection (skip group `no-replay-protection`). To enable replay protection in the
   local test instance, set `$GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['form_crshield']['replayProtection'] = '1';`
   and flush all caches.

   * `.Build/vendor/bin/codecept run acceptance --env local -c .Build/Acceptance/AcceptanceTestsPhpBrowser.yml --skip-group replay-protection`
   * `.Build/vendor/bin/codecept run acceptance --env local -c .Build/Acceptance/AcceptanceTestsPhpBrowser.yml --skip-group no-replay-protection`
