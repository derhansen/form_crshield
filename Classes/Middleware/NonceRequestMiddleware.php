<?php

declare(strict_types=1);

namespace Derhansen\FormCrshield\Middleware;

use Derhansen\FormCrshield\Service\ChallengeResponseService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\Locking\Exception\LockAcquireWouldBlockException;
use TYPO3\CMS\Core\Locking\Exception\LockCreateException;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Locking\LockingStrategyInterface;
use TYPO3\CMS\Core\RateLimiter\RateLimiterFactory;

/**
 * Uncached endpoint (route: /form-crshield/nonce) which issues a single-use nonce for the challenge/response
 * spam shield. The nonce can not be part of the (cacheable) form output, since a cached nonce would be shared
 * by all visitors and invalidated after the first submission.
 *
 * The endpoint is rate limited per client IP to prevent abuse. Note that the endpoint is not a spam vector on
 * its own: to get a submission accepted, a client still needs a valid page-bound challenge response AND a
 * single-use nonce. Handing out nonces does not help a client that can not solve the page challenge.
 *
 * Expired nonces are removed by a randomly triggered garbage collection of the nonce cache (extension setting
 * garbageCollectionProbability), so the cache does not grow unbounded if the scheduler task is not configured.
 */
final class NonceRequestMiddleware implements MiddlewareInterface
{
    public const ROUTE_PATH = '/form-crshield/nonce';
    private const DEFAULT_GC_PROBABILITY = 1;

    public function __construct(
        private readonly ChallengeResponseService $challengeResponseService,
        private readonly Context $context,
        private readonly RateLimiterFactory $rateLimiterFactory,
        private readonly ExtensionConfiguration $extensionConfiguration,
        private readonly LockFactory $lockFactory,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = rtrim($request->getUri()->getPath(), '/');
        if ($path !== self::ROUTE_PATH && !str_ends_with($path, self::ROUTE_PATH)) {
            return $handler->handle($request);
        }

        if (!$this->isAllowedFetchMetadata($request)) {
            return (new JsonResponse(['error' => 'Forbidden'], 403))
                ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        }

        $limiter = $this->rateLimiterFactory->createRequestBasedLimiter($request, [
            'id' => 'form-crshield-nonce',
            'policy' => 'sliding_window',
            'limit' => 60,
            'interval' => '1 minute',
        ]);
        $rateLimit = $limiter->consume();
        if (!$rateLimit->isAccepted()) {
            $retryAfter = max(0, $rateLimit->getRetryAfter()->getTimestamp() - $this->getCurrentTimestamp());
            return (new JsonResponse(['error' => 'Too many requests'], 429))
                ->withHeader('Retry-After', (string)$retryAfter)
                ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        }

        $nonce = $this->challengeResponseService->createNonce();
        $this->collectGarbageRandomly();

        return (new JsonResponse(['nonce' => $nonce]))
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate, private')
            ->withHeader('Pragma', 'no-cache');
    }

    /**
     * Runs the garbage collection of the nonce cache with the configured probability (in percent). Only
     * expired entries are removed. A non-blocking lock ensures that only one garbage collection runs at a time.
     */
    private function collectGarbageRandomly(): void
    {
        $settings = $this->extensionConfiguration->get('form_crshield');
        $probability = min(100, (int)($settings['garbageCollectionProbability'] ?? self::DEFAULT_GC_PROBABILITY));
        if ($probability <= 0 || random_int(1, 100) > $probability) {
            return;
        }

        try {
            $locker = $this->lockFactory->createLocker(
                'form-crshield-gc',
                LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK
            );
            if (!$locker->acquire(LockingStrategyInterface::LOCK_CAPABILITY_EXCLUSIVE | LockingStrategyInterface::LOCK_CAPABILITY_NOBLOCK)) {
                return;
            }
        } catch (LockAcquireWouldBlockException|LockCreateException) {
            // Garbage collection is already running or no lock available. Issuing the nonce must not fail.
            return;
        }

        try {
            $this->challengeResponseService->collectGarbage();
        } finally {
            $locker->release();
        }
    }

    private function isAllowedFetchMetadata(ServerRequestInterface $request): bool
    {
        return $request->getHeaderLine('Sec-Fetch-Site') !== 'cross-site'
            && $request->getHeaderLine('Sec-Fetch-Mode') !== 'navigate';
    }

    private function getCurrentTimestamp(): int
    {
        return (int)$this->context->getPropertyFromAspect('date', 'timestamp');
    }
}
