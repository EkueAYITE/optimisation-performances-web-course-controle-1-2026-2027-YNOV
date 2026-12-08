<?php

namespace App\Controller;

use App\Repository\GalaxyRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final class CarouselController extends AbstractController
{
    private const CACHE_KEY = 'carousel_items_v1';
    private const CACHE_TTL_SECONDS = 3600;
    private const TEMPLATE_VERSION = 'carousel-tpl-v1';

    #[Route('/carousel', name: 'app_carousel')]
    public function index(Request $request, GalaxyRepository $galaxyRepository, CacheInterface $cache): Response
    {
        $carousel = $cache->get(self::CACHE_KEY, function (ItemInterface $item) use ($galaxyRepository): array {
            $item->expiresAfter(self::CACHE_TTL_SECONDS);

            return $galaxyRepository->findCarouselItems();
        });

        $etag = substr(
            hash('sha256', json_encode($carousel, \JSON_THROW_ON_ERROR).'|'.self::TEMPLATE_VERSION),
            0,
            32
        );

        $response = new Response();
        $response->setPublic();
        $response->setMaxAge(600);
        $response->setSharedMaxAge(self::CACHE_TTL_SECONDS);
        $response->headers->addCacheControlDirective('stale-while-revalidate', '86400');
        $response->setEtag($etag);

        if ($response->isNotModified($request)) {
            return $response;
        }

        return $this->render('carousel/index.html.twig', [
            'carousel' => $carousel,
        ], $response);
    }
}
