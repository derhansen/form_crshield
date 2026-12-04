<?php

namespace Tests\Acceptance;

use Codeception\Attribute\Group;
use PHPUnit\Framework\Assert;

/**
 * Simulates a client, which calculates the response (and fetches a nonce) without JavaScript.
 *
 * Tests in group "replay-protection" require enabled replay protection, tests in group "no-replay-protection"
 * require disabled replay protection (see .github/workflows/AcceptanceTests.yml).
 */
class ReplayProtectionCest
{
    private const FORM = 'simpleform-1';
    private const NONCE_PATTERN = '/^[a-f0-9]{32}\.\d{10}\.[a-f0-9]+$/';
    private const REJECTED_MESSAGE = 'rejected as possible spam';

    #[Group('no-replay-protection')]
    public function formWithoutReplayProtectionCanBeSubmittedWithResponse(\AcceptanceTester $I): void
    {
        $response = $this->getResponse($I);
        $I->dontSeeElement('#' . self::FORM . '-cr-nonce');
        $this->submitForm($I, ['text-1' => 'test', 'cr-field' => $response]);
        $I->see('SUCCESS');
    }

    #[Group('no-replay-protection')]
    public function nonceEndpointIsNotActiveWithoutReplayProtection(\AcceptanceTester $I): void
    {
        $I->amOnPage('/form-crshield/nonce');
        $I->seeResponseCodeIs(404);
    }

    #[Group('replay-protection')]
    public function nonceEndpointReturnsUncachedSignedNonce(\AcceptanceTester $I): void
    {
        $I->amOnPage('/form-crshield/nonce');
        $I->seeResponseCodeIs(200);
        Assert::assertMatchesRegularExpression(self::NONCE_PATTERN, $this->grabNonce($I));
        Assert::assertStringContainsString('no-store', implode(',', $I->grabResponseHeaders('Cache-Control')));
    }

    #[Group('replay-protection')]
    public function nonceEndpointRejectsCrossSiteRequest(\AcceptanceTester $I): void
    {
        $I->haveHttpHeader('Sec-Fetch-Site', 'cross-site');
        $I->amOnPage('/form-crshield/nonce');
        $I->seeResponseCodeIs(403);
    }

    #[Group('replay-protection')]
    public function nonceEndpointRejectsNavigationRequest(\AcceptanceTester $I): void
    {
        $I->haveHttpHeader('Sec-Fetch-Site', 'none');
        $I->haveHttpHeader('Sec-Fetch-Mode', 'navigate');
        $I->amOnPage('/form-crshield/nonce');
        $I->seeResponseCodeIs(403);
    }

    #[Group('replay-protection')]
    public function formCanBeSubmittedWithResponseAndNonce(\AcceptanceTester $I): void
    {
        $nonce = $this->fetchNonce($I);
        $response = $this->getResponse($I);
        $this->submitForm($I, ['text-1' => 'test', 'cr-field' => $response, 'cr-nonce' => $nonce]);
        $I->see('SUCCESS');
    }

    #[Group('replay-protection')]
    public function replayedSubmissionIsRejected(\AcceptanceTester $I): void
    {
        $nonce = $this->fetchNonce($I);
        $response = $this->getResponse($I);
        $this->submitForm($I, ['text-1' => 'test', 'cr-field' => $response, 'cr-nonce' => $nonce]);
        $I->see('SUCCESS');

        $I->amOnPage('/simple-form');
        $this->submitForm($I, ['text-1' => 'test', 'cr-field' => $response, 'cr-nonce' => $nonce]);
        $I->dontSee('SUCCESS');
        $I->see(self::REJECTED_MESSAGE);
    }

    #[Group('replay-protection')]
    public function submissionWithoutNonceIsRejected(\AcceptanceTester $I): void
    {
        $response = $this->getResponse($I);
        $this->submitForm($I, ['text-1' => 'test', 'cr-field' => $response]);
        $I->dontSee('SUCCESS');
        $I->seeElement('#' . self::FORM . '-cr-nonce');
    }

    #[Group('replay-protection')]
    public function submissionWithForgedNonceIsRejected(\AcceptanceTester $I): void
    {
        [$random, $expires, $hmac] = explode('.', $this->fetchNonce($I));
        $forgedNonce = $random . '.' . ($expires + 3600) . '.' . $hmac;
        $response = $this->getResponse($I);
        $this->submitForm($I, ['text-1' => 'test', 'cr-field' => $response, 'cr-nonce' => $forgedNonce]);
        $I->dontSee('SUCCESS');
    }

    #[Group('replay-protection')]
    public function nonceIsNotUsedIfFormValidationFails(\AcceptanceTester $I): void
    {
        $nonce = $this->fetchNonce($I);
        $response = $this->getResponse($I);
        $this->submitForm($I, ['text-1' => '', 'cr-field' => $response, 'cr-nonce' => $nonce]);
        $I->see('This field is mandatory.');

        $this->submitForm($I, ['text-1' => 'test', 'cr-nonce' => $nonce]);
        $I->see('SUCCESS');
    }

    #[Group('replay-protection')]
    public function formWithSummaryPageCanBeSubmittedWithNonce(\AcceptanceTester $I): void
    {
        $form = 'simpleformwithsummary-2';
        $nonce = $this->fetchNonce($I);
        $response = $this->getResponse($I, '/simple-form-with-summary', $form);
        $I->dontSeeElement('#' . $form . '[data-crshield-nonce-url]');
        $this->submitForm($I, ['text-1' => 'test', 'cr-field' => $response], $form);
        $I->see('Summary step');

        // A summary page does not render the nonce field, so the nonce URL is added to the form tag
        $I->seeElement('#' . $form . '[data-crshield-nonce-url]');
        $this->submitForm($I, ['cr-nonce' => $nonce, '__currentPage' => '2'], $form);
        $I->see('SUCCESS');
    }

    #[Group('replay-protection')]
    public function nonceIsOnlyRequiredOnLastPageOfMultipleStepForm(\AcceptanceTester $I): void
    {
        $form = 'multiplestepform-3';
        $nonce = $this->fetchNonce($I);
        $response = $this->getResponse($I, '/multiple-step-form', $form);
        $I->dontSeeElement('#' . $form . '-cr-nonce');
        $this->submitForm($I, ['text-1' => 'test', 'cr-field' => $response], $form);

        $I->seeElement('#' . $form . '-cr-nonce');
        // Page 2 contains a "previous" and a "submit" button with the same name, so the target page is set explicitly
        $this->submitForm($I, ['text-2' => 'test', 'cr-nonce' => $nonce, '__currentPage' => '2'], $form);
        $I->see('SUCCESS');
    }

    private function fetchNonce(\AcceptanceTester $I): string
    {
        $I->amOnPage('/form-crshield/nonce');
        return $this->grabNonce($I);
    }

    private function grabNonce(\AcceptanceTester $I): string
    {
        return (string)(json_decode($I->grabPageSource(), true)['nonce'] ?? '');
    }

    /**
     * Opens the form and calculates the response like FormCrShield.js does
     */
    private function getResponse(\AcceptanceTester $I, string $page = '/simple-form', string $form = self::FORM): string
    {
        $I->amOnPage($page);
        $I->see('Step');

        [$method, $expiration, $hmac] = explode('|', base64_decode($I->grabValueFrom('#' . $form . '-cr-field')));
        $result = $method === '2' ? strrev($hmac) : str_rot13($hmac);
        return base64_encode(implode('|', [$method, $expiration, $result]));
    }

    private function submitForm(\AcceptanceTester $I, array $fields, string $form = self::FORM): void
    {
        $I->submitForm(
            '#' . $form,
            ['tx_form_formframework' => [$form => $fields]],
            isset($fields['__currentPage']) ? null : 'tx_form_formframework[' . $form . '][__currentPage]'
        );
    }
}
