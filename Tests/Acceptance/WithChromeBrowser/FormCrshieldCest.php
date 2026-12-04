<?php

namespace Tests\Acceptance;

use Codeception\Attribute\Group;

/**
 * Test suite executed in chrome webbrowser with JavaScript enabled. All form tests respect the default
 * delay of 3 seconds.
 */
class FormCrshieldCest
{
    public function rootPageIsShown(\AcceptanceTester $I): void
    {
        $I->amOnPage('/');
        $I->see('Root Page');
    }

    public function simpleFormCanNotBeSubmittedIfDefaultDelayNotPassed(\AcceptanceTester $I): void
    {
        $I->amOnPage('simple-form');
        $I->see('Step');
        $I->fillField(['id' => 'simpleform-1-text-1'], 'test');
        $I->waitForText('Submit', 5);
        $I->click('Submit');
        $I->dontSee('SUCCESS');
    }

    public function simpleFormCanBeSubmitted(\AcceptanceTester $I): void
    {
        $I->amOnPage('simple-form');
        $I->wait(4);
        $I->see('Step');
        $I->fillField(['id' => 'simpleform-1-text-1'], 'test');
        $I->waitForText('Submit', 5);
        $I->click('Submit');
        $I->waitForText('SUCCESS', 5);
    }

    public function simpleFormWithSummaryCanBeSubmitted(\AcceptanceTester $I): void
    {
        $I->amOnPage('simple-form-with-summary');
        $I->wait(4);
        $I->see('Step');
        $I->fillField(['id' => 'simpleformwithsummary-2-text-1'], 'test');
        $I->click('Next step');
        $I->waitForText('Summary step', 5);
        $I->waitForText('Submit', 5);
        $I->click('Submit');
        $I->waitForText('SUCCESS', 5);
    }

    public function multipleStepFormCanBeSubmitted(\AcceptanceTester $I): void
    {
        $I->amOnPage('multiple-step-form');
        $I->wait(4);
        $I->see('Step');
        $I->fillField(['id' => 'multiplestepform-3-text-1'], 'test');
        $I->click('Next step');
        $I->waitForText('Submit', 5);
        $I->click('Submit');
        $I->waitForText('SUCCESS', 5);
    }

    public function multipleStepFormWithSummaryCanBeSubmitted(\AcceptanceTester $I): void
    {
        $I->amOnPage('multiple-step-form-with-summary');
        $I->wait(4);
        $I->see('Step');
        $I->fillField(['id' => 'multiplestepformwithsummary-4-text-1'], 'test');
        $I->click('Next step');
        $I->waitForElement('#multiplestepformwithsummary-4-text-2', 5);
        $I->click('Next step');
        $I->waitForText('Summary step', 5);
        $I->waitForText('Submit', 5);
        $I->click('Submit');
        $I->waitForText('SUCCESS', 5);
    }

    public function serverSideValidationCanBeSubmittedWithValidValues(\AcceptanceTester $I): void
    {
        $I->amOnPage('server-side-validation');
        $I->wait(4);
        $I->see('Step');
        $I->checkOption('#serverSideValidation-6-multicheckbox-1-0');
        $I->checkOption('#serverSideValidation-6-multicheckbox-1-1');
        $I->waitForText('Submit', 5);
        $I->click('Submit');
        $I->waitForText('SUCCESS', 5);
    }

    public function serverSideValidationSubmitWithEmptyValuesThenResubmit(\AcceptanceTester $I): void
    {
        $I->amOnPage('server-side-validation');
        $I->wait(4);
        $I->see('Step');
        $I->click('Submit');
        $I->waitForText('This field is mandatory.', 5);
        $I->checkOption('#serverSideValidation-6-multicheckbox-1-0');
        $I->checkOption('#serverSideValidation-6-multicheckbox-1-1');
        $I->waitForText('Submit', 5);
        $I->click('Submit');
        $I->waitForText('SUCCESS', 5);
    }

    #[Group('replay-protection')]
    public function multipleStepFormCanBeSubmittedAfterGoingBackFromLastPage(\AcceptanceTester $I): void
    {
        $I->amOnPage('multiple-step-form');
        $I->wait(4);
        $I->fillField(['id' => 'multiplestepform-3-text-1'], 'test');
        $I->click('Next step');
        $I->waitForText('Previous step', 5);
        $I->click('Previous step');
        $I->waitForElement('#multiplestepform-3-text-1', 5);
        $I->click('Next step');
        $I->waitForText('Submit', 5);
        $I->click('Submit');
        $I->waitForText('SUCCESS', 5);
    }

    #[Group('replay-protection')]
    public function doubleClickOnSubmitResultsInOneSubmission(\AcceptanceTester $I): void
    {
        $I->amOnPage('simple-form');
        $I->wait(4);
        $I->fillField(['id' => 'simpleform-1-text-1'], 'test');
        $I->doubleClick(['xpath' => '//button[normalize-space()="Submit"]']);
        $I->waitForText('SUCCESS', 5);
        $I->dontSee('rejected as possible spam');
    }

    #[Group('replay-protection')]
    public function submissionPreventedByOtherFormSubmitHandlerIsRespected(\AcceptanceTester $I): void
    {
        $I->amOnPage('simple-form');
        $I->wait(4);
        $I->fillField(['id' => 'simpleform-1-text-1'], 'test');
        // Simulates e.g. a custom JavaScript validation, which prevents the submission
        $I->executeJS('document.getElementById("simpleform-1").addEventListener("submit", event => event.preventDefault())');
        $I->click('Submit');
        $I->wait(2);
        $I->dontSee('SUCCESS');
        $I->seeElement('#simpleform-1-text-1');
    }
}
