<?php

namespace App\Command;

use App\Repository\DirectusFilesRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'app:images:optimize',
    description: 'Generates resized WebP variants (main-960, main-480, thumb) and updates config/image_dimensions.json.',
)]
final class OptimizeImagesCommand extends Command
{
    private const VARIANTS = [
        'main960' => ['dir' => 'main-960', 'maxWidth' => 960, 'maxHeight' => 1280, 'quality' => 80],
        'main480' => ['dir' => 'main-480', 'maxWidth' => 480, 'maxHeight' => 960, 'quality' => 78],
        'thumb' => ['dir' => 'thumb', 'maxWidth' => 200, 'maxHeight' => 112, 'quality' => 75],
    ];

    public function __construct(
        private readonly DirectusFilesRepository $directusFilesRepository,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('force', 'f', InputOption::VALUE_NONE, 'Regenerate existing WebP variants');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!\function_exists('imagewebp')) {
            $io->error('The PHP GD extension with WebP support is required.');

            return Command::FAILURE;
        }

        $force = (bool) $input->getOption('force');
        $sourceDir = $this->projectDir.'/assets/img';
        $publicImgDir = $this->projectDir.'/public/img';
        $dimensionsPath = $this->projectDir.'/config/image_dimensions.json';

        foreach (self::VARIANTS as $variant) {
            $dir = $publicImgDir.'/'.$variant['dir'];
            if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
                $io->error(sprintf('Unable to create directory "%s".', $dir));

                return Command::FAILURE;
            }
        }

        $dimensions = [];
        if (is_file($dimensionsPath)) {
            $decoded = json_decode((string) file_get_contents($dimensionsPath), true);
            if (\is_array($decoded)) {
                $dimensions = $decoded;
            }
        }

        $rows = $this->directusFilesRepository->createQueryBuilder('df')
            ->select('DISTINCT df.filename_disk')
            ->innerJoin('App\Entity\ModelesFiles', 'mf', 'WITH', 'mf.directus_files_id = df.id')
            ->where('df.filename_disk IS NOT NULL')
            ->getQuery()
            ->getScalarResult();

        $processed = 0;
        $skipped = 0;

        foreach ($rows as $row) {
            $filename = $row['filename_disk'];
            $sourcePath = $sourceDir.'/'.$filename;
            if (!is_file($sourcePath)) {
                continue;
            }

            $uuid = pathinfo($filename, \PATHINFO_FILENAME);
            $allExist = isset($dimensions[$uuid]);
            foreach (self::VARIANTS as $variant) {
                if (!is_file($publicImgDir.'/'.$variant['dir'].'/'.$uuid.'.webp')) {
                    $allExist = false;
                    break;
                }
            }

            if ($allExist && !$force) {
                ++$skipped;
                continue;
            }

            $image = $this->loadImage($sourcePath);
            if (null === $image) {
                $io->warning(sprintf('Skipping unsupported image "%s".', $filename));
                continue;
            }

            $image = $this->applyExifOrientation($image, $sourcePath);
            $origWidth = imagesx($image);
            $origHeight = imagesy($image);

            $entry = [];
            foreach (self::VARIANTS as $key => $variant) {
                [$targetW, $targetH] = $this->fitDimensions(
                    $origWidth,
                    $origHeight,
                    $variant['maxWidth'],
                    $variant['maxHeight']
                );

                $resized = imagecreatetruecolor($targetW, $targetH);
                imagealphablending($resized, false);
                imagesavealpha($resized, true);
                imagecopyresampled($resized, $image, 0, 0, 0, 0, $targetW, $targetH, $origWidth, $origHeight);

                $destPath = $publicImgDir.'/'.$variant['dir'].'/'.$uuid.'.webp';
                imagewebp($resized, $destPath, $variant['quality']);
                imagedestroy($resized);

                $entry[$key] = [$targetW, $targetH];
            }

            imagedestroy($image);
            $dimensions[$uuid] = $entry;
            ++$processed;
        }

        ksort($dimensions);
        file_put_contents(
            $dimensionsPath,
            json_encode($dimensions, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES)."\n"
        );

        $io->success(sprintf('Processed %d images (%d skipped). Saved dimensions to %s.', $processed, $skipped, $dimensionsPath));

        return Command::SUCCESS;
    }

    private function loadImage(string $path): ?\GdImage
    {
        $ext = strtolower(pathinfo($path, \PATHINFO_EXTENSION));

        return match ($ext) {
            'jpg', 'jpeg' => @imagecreatefromjpeg($path) ?: null,
            'png' => @imagecreatefrompng($path) ?: null,
            'webp' => @imagecreatefromwebp($path) ?: null,
            default => null,
        };
    }

    private function applyExifOrientation(\GdImage $image, string $path): \GdImage
    {
        if (!\function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $orientation = $exif['Orientation'] ?? 1;

        return match ($orientation) {
            3 => imagerotate($image, 180, 0) ?: $image,
            6 => imagerotate($image, -90, 0) ?: $image,
            8 => imagerotate($image, 90, 0) ?: $image,
            default => $image,
        };
    }

    /**
     * @return array{int, int}
     */
    private function fitDimensions(int $width, int $height, int $maxWidth, int $maxHeight): array
    {
        $ratio = min($maxWidth / max(1, $width), $maxHeight / max(1, $height), 1.0);

        return [
            max(1, (int) round($width * $ratio)),
            max(1, (int) round($height * $ratio)),
        ];
    }
}
