<?php

declare(strict_types=1);

namespace Derhansen\FormCrshield\Middleware;

use Derhansen\FormCrshield\Service\NonceService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Http\JsonResponse;
use TYPO3\CMS\Core\RateLimiter\RateLimiterFactory;

/**
 * Uncached endpoint (route: /form-crshield/nonce), which issues a signed single-use nonce for the optional replay
 * protection. Issuing a nonce does not write any data. The endpoint is only active, if replay protection is
 * enabled, and is rate limited per client IP.
 */
final class NonceRequestMiddleware implements MiddlewareInterface
{
    private const CACHE_CONTROL = 'no-store, no-cache, must-revalidate, private';

    public function __construct(
        private readonly NonceService $nonceService,
        private readonly Context $context,
        private readonly RateLimiterFactory $rateLimiterFactory,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Only handle requests for nonce API route
        if (!str_ends_with(rtrim($request->getUri()->getPath(), '/'), '/form-crshield/nonce')
            || !$this->nonceService->isReplayProtectionEnabled()
        ) {
            return $handler->handle($request);
        }

        // Only allow requests made by scripts of the website itself
        if ($request->getHeaderLine('Sec-Fetch-Site') === 'cross-site'
            || $request->getHeaderLine('Sec-Fetch-Mode') === 'navigate'
        ) {
            return (new JsonResponse(['error' => 'Forbidden'], 403))->withHeader('Cache-Control', self::CACHE_CONTROL);
        }

        $rateLimit = $this->rateLimiterFactory->createRequestBasedLimiter($request, [
            'id' => 'form-crshield-nonce',
            'policy' => 'sliding_window',
            'limit' => 60,
            'interval' => '1 minute',
        ])->consume();
        if (!$rateLimit->isAccepted()) {
            $retryAfter = max(0, $rateLimit->getRetryAfter()->getTimestamp() - $this->getCurrentTimestamp());
            return (new JsonResponse(['error' => 'Too many requests'], 429))
                ->withHeader('Retry-After', (string)$retryAfter)
                ->withHeader('Cache-Control', self::CACHE_CONTROL);
        }

        return (new JsonResponse(['nonce' => $this->nonceService->createNonce()]))
            ->withHeader('Cache-Control', self::CACHE_CONTROL);
    }

    private function getCurrentTimestamp(): int
    {
        return (int)$this->context->getPropertyFromAspect('date', 'timestamp');
    }
}
