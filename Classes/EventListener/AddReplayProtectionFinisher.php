<?php

declare(strict_types=1);

namespace Derhansen\FormCrshield\EventListener;

use Derhansen\FormCrshield\Domain\Finishers\ReplayProtectionFinisher;
use Derhansen\FormCrshield\Service\NonceService;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Http\ApplicationType;
use TYPO3\CMS\Form\Domain\Configuration\ConfigurationService;
use TYPO3\CMS\Form\Domain\Configuration\Exception\PrototypeNotFoundException;
use TYPO3\CMS\Form\Mvc\Persistence\Event\AfterFormDefinitionLoadedEvent;

/**
 * Adds the replay protection finisher as first finisher to all forms rendered in frontend context, if replay
 * protection is enabled. The finisher is added to the loaded form definition before the form is built, so it is
 * never persisted.
 */
final class AddReplayProtectionFinisher
{
    /**
     * The finisher is added with a string key, so numeric finisher indexes used by TypoScript form definition
     * overrides (e.g. "finishers.0.options") still address the same finishers.
     */
    private const FINISHER_KEY = 'formCrShieldReplayProtection';

    public function __construct(
        private readonly NonceService $nonceService,
        private readonly ConfigurationService $configurationService,
        private readonly LoggerInterface $logger,
    ) {}

    #[AsEventListener('derhansen/form_crshield/add-replay-protection-finisher')]
    public function __invoke(AfterFormDefinitionLoadedEvent $event): void
    {
        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;
        if (!$request instanceof ServerRequestInterface
            || !ApplicationType::fromRequest($request)->isFrontend()
            || !$this->nonceService->isReplayProtectionEnabled()
        ) {
            return;
        }

        $formDefinition = $event->getFormDefinition();
        $finishers = (array)($formDefinition['finishers'] ?? []);
        foreach ($finishers as $finisher) {
            if (($finisher['identifier'] ?? '') === ReplayProtectionFinisher::IDENTIFIER) {
                return;
            }
        }

        $prototypeName = (string)($formDefinition['prototypeName'] ?? 'standard');
        if (!$this->isFinisherAvailable($prototypeName)) {
            $this->logger->warning(
                'Replay protection finisher is not available in form prototype. Replay protection is not active for the form.',
                ['prototype' => $prototypeName, 'form' => $formDefinition['identifier'] ?? '']
            );
            return;
        }

        $formDefinition['finishers'] = [self::FINISHER_KEY => ['identifier' => ReplayProtectionFinisher::IDENTIFIER]] + $finishers;
        $event->setFormDefinition($formDefinition);
    }

    private function isFinisherAvailable(string $prototypeName): bool
    {
        try {
            $prototype = $this->configurationService->getPrototypeConfiguration($prototypeName);
        } catch (PrototypeNotFoundException) {
            return false;
        }
        return isset($prototype['finishersDefinition'][ReplayProtectionFinisher::IDENTIFIER]['implementationClassName']);
    }
}
