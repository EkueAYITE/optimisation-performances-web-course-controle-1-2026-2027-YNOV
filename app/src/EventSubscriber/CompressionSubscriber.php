<?php

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Compresses eligible text responses with gzip when the client supports it.
 */
final class CompressionSubscriber implements EventSubscriberInterface
{
    private const MIN_COMPRESS_BYTES = 1024;
    private const COMPRESSIBLE_PREFIXES = [
        'text/html',
        'text/css',
        'application/javascript',
        'text/javascript',
        'application/json',
        'image/svg+xml',
    ];

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['onKernelResponse', -256],
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $response = $event->getResponse();

        if (200 !== $response->getStatusCode() || $response->headers->has('Content-Encoding')) {
            return;
        }

        if (!\function_exists('gzencode') || !str_contains($request->headers->get('Accept-Encoding', ''), 'gzip')) {
            return;
        }

        $contentType = strtolower((string) $response->headers->get('Content-Type', ''));
        $isCompressible = false;
        foreach (self::COMPRESSIBLE_PREFIXES as $prefix) {
            if (str_starts_with($contentType, $prefix)) {
                $isCompressible = true;
                break;
            }
        }

        if (!$isCompressible) {
            return;
        }

        $content = $response->getContent();
        if (!\is_string($content) || \strlen($content) <= self::MIN_COMPRESS_BYTES) {
            return;
        }

        $compressed = gzencode($content, 6);
        if (false === $compressed) {
            return;
        }

        $response->setContent($compressed);
        $response->headers->set('Content-Encoding', 'gzip');
        $response->headers->set('Content-Length', (string) \strlen($compressed));
        $response->setVary('Accept-Encoding', false);
    }
}
