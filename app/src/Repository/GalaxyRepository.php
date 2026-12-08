<?php

namespace App\Repository;

use App\Entity\Galaxy;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * @extends ServiceEntityRepository<Galaxy>
 */
class GalaxyRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct($registry, Galaxy::class);
    }

    /**
     * Fetches all published galaxy items and their associated files in a single SQL JOIN query.
     *
     * @return list<array{
     *     id: string,
     *     title: string,
     *     description: string,
     *     altBase: string,
     *     files: list<array{
     *         uuid: string,
     *         filename_disk: string,
     *         alt: string,
     *         main960Url: string,
     *         main480Url: string,
     *         thumbUrl: string,
     *         mainWidth: int,
     *         mainHeight: int,
     *         thumbWidth: int,
     *         thumbHeight: int,
     *     }>
     * }>
     */
    public function findCarouselItems(): array
    {
        $sql = <<<'SQL'
            SELECT
                g.id AS galaxy_id,
                g.title AS galaxy_title,
                g.description AS galaxy_description,
                g.sort AS galaxy_sort,
                df.id AS file_id,
                df.filename_disk,
                df.title AS file_title,
                df.width AS file_width,
                df.height AS file_height
            FROM galaxy g
            INNER JOIN modeles_files mf ON mf.modeles_id = g.modele
            INNER JOIN directus_files df ON df.id = mf.directus_files_id
            WHERE g.status = :status
            ORDER BY g.sort ASC NULLS LAST, CAST(mf.id AS INTEGER) ASC
        SQL;

        $rows = $this->getEntityManager()
            ->getConnection()
            ->fetchAllAssociative($sql, ['status' => 'published']);

        $dimensions = $this->loadImageDimensions();
        $items = [];

        foreach ($rows as $row) {
            $galaxyId = (string) $row['galaxy_id'];
            if (!isset($items[$galaxyId])) {
                $plainTitle = trim((string) preg_replace(
                    '/\s+/',
                    ' ',
                    html_entity_decode(strip_tags((string) $row['galaxy_title']), \ENT_QUOTES | \ENT_HTML5, 'UTF-8')
                ));

                $items[$galaxyId] = [
                    'id' => $galaxyId,
                    'title' => (string) $row['galaxy_title'],
                    'description' => (string) $row['galaxy_description'],
                    'altBase' => $plainTitle,
                    'files' => [],
                ];
            }

            $filenameDisk = (string) ($row['filename_disk'] ?? '');
            if ('' === $filenameDisk) {
                continue;
            }

            $uuid = pathinfo($filenameDisk, \PATHINFO_FILENAME);
            $photoIndex = \count($items[$galaxyId]['files']) + 1;
            $fileTitle = trim((string) ($row['file_title'] ?? ''));
            $alt = '' !== $fileTitle
                ? sprintf('%s — %s (photo %d)', $items[$galaxyId]['altBase'], $fileTitle, $photoIndex)
                : sprintf('%s (photo %d)', $items[$galaxyId]['altBase'], $photoIndex);

            $dims = $dimensions[$uuid] ?? null;
            if (\is_array($dims) && isset($dims['main960'], $dims['thumb'])) {
                $mainWidth = (int) $dims['main960'][0];
                $mainHeight = (int) $dims['main960'][1];
                $thumbWidth = (int) $dims['thumb'][0];
                $thumbHeight = (int) $dims['thumb'][1];
            } else {
                $rawW = max(1, (int) ($row['file_width'] ?? 960));
                $rawH = max(1, (int) ($row['file_height'] ?? 640));
                $mainRatio = min(960 / $rawW, 1280 / $rawH, 1.0);
                $mainWidth = max(1, (int) round($rawW * $mainRatio));
                $mainHeight = max(1, (int) round($rawH * $mainRatio));
                $thumbRatio = min(200 / $rawW, 112 / $rawH, 1.0);
                $thumbWidth = max(1, (int) round($rawW * $thumbRatio));
                $thumbHeight = max(1, (int) round($rawH * $thumbRatio));
            }

            $items[$galaxyId]['files'][] = [
                'uuid' => $uuid,
                'filename_disk' => $filenameDisk,
                'alt' => $alt,
                'main960Url' => '/img/main-960/'.$uuid.'.webp',
                'main480Url' => '/img/main-480/'.$uuid.'.webp',
                'thumbUrl' => '/img/thumb/'.$uuid.'.webp',
                'mainWidth' => $mainWidth,
                'mainHeight' => $mainHeight,
                'thumbWidth' => $thumbWidth,
                'thumbHeight' => $thumbHeight,
            ];
        }

        return array_values($items);
    }

    /**
     * @return array<string, array{main960?: array{int, int}, main480?: array{int, int}, thumb?: array{int, int}}>
     */
    private function loadImageDimensions(): array
    {
        $path = $this->projectDir.'/config/image_dimensions.json';
        if (!is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return \is_array($decoded) ? $decoded : [];
    }
}
