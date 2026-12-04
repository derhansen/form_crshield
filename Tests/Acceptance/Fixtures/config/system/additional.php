<?php

// The acceptance tests are executed with and without replay protection (see .github/workflows/AcceptanceTests.yml)
if (getenv('FORM_CRSHIELD_REPLAY_PROTECTION') === '1') {
    $GLOBALS['TYPO3_CONF_VARS']['EXTENSIONS']['form_crshield']['replayProtection'] = '1';
}
