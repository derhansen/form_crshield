<?php

declare(strict_types=1);

namespace Derhansen\FormCrshield\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Crypto\Random;
use TYPO3\CMS\Core\Locking\Exception\LockAcquireWouldBlockException;
use TYPO3\CMS\Core\Locking\Exception\LockCreateException;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;

/**
 * Single-use nonces for the optional replay protection.
 *
 * A nonce is signed and contains its expiration time ("<random>.<expires>.<hmac>"), so issuing a nonce does not
 * require any storage. Only used nonces are stored (until they expire), so a nonce can be used once.
 */
final class NonceService
{
    /**
     * The nonce is fetched right before the final form submission, so a short lifetime is sufficient
     */
    public const LIFETIME = 300;

    /**
     * Probability in percent for a garbage collection of expired used nonces when a nonce is used
     */
    private const GC_PROBABILITY = 1;

    private const HMAC_SECRET = 'form_crshield_nonce';
    private const NONCE_PATTERN = '/^([a-f0-9]{32})\.(\d{10})\.([a-f0-9]+)$/';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly HashService $hashService,
        private readonly Random $random,
        private readonly Context $context,
        private readonly LockFactory $lockFactory,
        private readonly ExtensionConfiguration $extensionConfiguration,
        #[Autowire(service: 'cache.formcrshield')]
        private readonly FrontendInterface $usedNonceCache
    ) {}

    public function isReplayProtectionEnabled(): bool
    {
        return (bool)($this->extensionConfiguration->get('form_crshield')['replayProtection'] ?? false);
    }

    public function createNonce(): string
    {
        $data = $this->random->generateRandomHexString(32) . '.' . ($this->getCurrentTimestamp() + self::LIFETIME);
        return $data . '.' . $this->hashService->hmac($data, self::HMAC_SECRET);
    }

    /**
     * Returns true, if the nonce has a valid signature and is not expired. Does not check, if the nonce has
     * already been used.
     */
    public function isValidNonce(string $nonce): bool
    {
        return $this->getRemainingLifetime($nonce) > 0;
    }

    /**
     * Marks the nonce as used. Returns false, if the nonce is invalid, expired or has already been used.
     */
    public function useNonce(string $nonce): bool
    {
        $remainingLifetime = $this->getRemainingLifetime($nonce);
        if ($remainingLifetime <= 0) {
            $this->logger->debug('Nonce invalid or expired', ['nonce' => $nonce]);
            return false;
        }

        // The random part of a validly signed nonce is unique and only contains allowed cache identifier chars
        $identifier = explode('.', $nonce)[0];

        // Lock, so concurrent requests with the same nonce can not both pass the check. A single lock is used for
        // all nonces, since file based locks are not removed on release (one lock file per nonce would remain).
        $locker = $this->lockFactory->createLocker('form-crshield-nonce');
        $locker->acquire();
        try {
            if ($this->usedNonceCache->has($identifier)) {
                $this->logger->debug('Nonce already used', ['nonce' => $nonce]);
                return false;
            }
            $this->usedNonceCache->set($identifier, '', [], $remainingLifetime);
        } finally {
            $locker->release();
        }

        $this->logger->debug('Nonce used', ['nonce' => $nonce]);
        $this->collectGarbageRandomly();
        return true;
    }

    private function getRemainingLifetime(string $nonce): int
    {
        if (preg_match(self::NONCE_PATTERN, $nonce, $matches) !== 1) {
            return 0;
        }
        [, $random, $expires, $hmac] = $matches;
        if (!hash_equals($this->hashService->hmac($random . '.' . $expires, self::HMAC_SECRET), $hmac)) {
            return 0;
        }
        return max(0, (int)$expires - $this->getCurrentTimestamp());
    }

    /**
     * Removes expired used nonces. Only one garbage collection runs at a time.
     */
    private function collectGarbageRandomly(): void
    {
        if (random_int(1, 100) > self::GC_PROBABILITY) {
            return;
        }

        $capabilities = LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK;
        try {
            $locker = $this->lockFactory->createLocker('form-crshield-gc', $capabilities);
            if (!$locker->acquire($capabilities)) {
                return;
            }
        } catch (LockAcquireWouldBlockException|LockCreateException) {
            return;
        }

        try {
            $this->usedNonceCache->collectGarbage();
            $this->logger->debug('Garbage collection of used nonces executed');
        } finally {
            $locker->release();
        }
    }

    private function getCurrentTimestamp(): int
    {
        return (int)$this->context->getPropertyFromAspect('date', 'timestamp');
    }
}
