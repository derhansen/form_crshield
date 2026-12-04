<?php

declare(strict_types=1);

namespace Derhansen\FormCrshield\Domain\Finishers;

use Derhansen\FormCrshield\EventListener\FormCrShield;
use Derhansen\FormCrshield\Service\NonceService;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;
use TYPO3\CMS\Form\Domain\Finishers\AbstractFinisher;

/**
 * Marks the nonce of the final form submission as used. If the nonce has already been used (replayed submission),
 * all further finishers are canceled. The finisher is automatically added as first finisher to all forms, if
 * replay protection is enabled (see AddReplayProtectionFinisher).
 */
final class ReplayProtectionFinisher extends AbstractFinisher
{
    public const IDENTIFIER = 'CrShieldReplayProtection';

    public function __construct(
        private readonly NonceService $nonceService
    ) {}

    protected function executeInternal(): ?string
    {
        $nonce = (string)($this->finisherContext->getFormValues()[FormCrShield::NONCE_FIELD_ID] ?? '');
        if ($this->nonceService->useNonce($nonce)) {
            return null;
        }

        $this->finisherContext->cancel();
        $message = LocalizationUtility::translate(
            'LLL:EXT:form_crshield/Resources/Private/Language/locallang.xlf:replayProtection.rejected',
            request: $this->finisherContext->getRequest()
        );
        return '<p class="form-crshield-error" role="alert">' . htmlspecialchars((string)$message) . '</p>';
    }
}
